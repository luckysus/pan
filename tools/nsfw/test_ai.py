"""Offline AI adapters and the real detector/queue contract. No paid API/model calls."""

import contextlib
import io
import json
import os
import shutil
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from unittest import mock

from PIL import Image

from ai_client import AIError, AIReviewer
import server


KEY = 'DUMMY-TEST-KEY-NOT-A-CREDENTIAL'


class Provider(BaseHTTPRequestHandler):
    requests = []
    mode = 'normal'
    sequence = []
    score = 0.1

    def log_message(self, *args):
        pass

    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length']))
        body = json.loads(raw)
        Provider.requests.append((self.path, dict(self.headers), body))
        if self.mode == 'redirect':
            self.send_response(302)
            self.send_header('Location', '/leak-target')
            self.end_headers()
            return
        if self.mode == 'error':
            self.send_response(401)
            self.end_headers()
            self.wfile.write((KEY + ' private provider body').encode())
            return
        score = Provider.sequence.pop(0) if Provider.sequence else Provider.score
        verdict = 'block' if score >= 0.85 else 'review' if score >= 0.6 else 'pass'
        answer = json.dumps({'score': score, 'verdict': verdict, 'reason': '模拟视觉判断'})
        if self.mode == 'refusal':
            result = {'choices': [{'message': {'refusal': 'not available', 'content': answer}}]}
        elif self.mode == 'bad-json':
            result = {'choices': [{'message': {'content': 'not JSON ' + KEY}}]}
        elif '/messages' in self.path:
            result = {'content': [{'type': 'text', 'text': answer}]}
        elif ':generateContent' in self.path:
            result = {'candidates': [{'finishReason': 'STOP', 'content': {'parts': [{'text': answer}]}}]}
        else:
            result = {'choices': [{'message': {'content': answer}}]}
        data = json.dumps(result).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)


class AITests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.httpd = ThreadingHTTPServer(('127.0.0.1', 0), Provider)
        threading.Thread(target=cls.httpd.serve_forever, daemon=True).start()
        cls.base = 'http://127.0.0.1:%d' % cls.httpd.server_port

    @classmethod
    def tearDownClass(cls):
        cls.httpd.shutdown()
        cls.httpd.server_close()

    def setUp(self):
        Provider.requests, Provider.sequence, Provider.mode, Provider.score = [], [], 'normal', 0.1
        self.image = Image.new('RGB', (32, 24), 'white')
        self.settings = {'format': 'openai', 'api_base': self.base + '/v1', 'api_key': KEY,
                         'model': 'test-vision', 'timeout': 5, 'max_tokens': 1024, 'video_timeout': 60}

    def reviewer(self, **changes):
        return AIReviewer(dict(self.settings, **changes))

    def detector(self):
        with contextlib.redirect_stderr(io.StringIO()):
            detector = server.Detector({'video': {'enabled': False}, 'models': [], 'log_requests': False})
        return detector

    def video_detector(self):
        detector = self.detector()
        detector.ffmpeg = 'fake-ffmpeg'
        detector.video_source = lambda payload: 'not-a-real-video'
        detector.maybe_cache = lambda src: (src, None)
        detector.probe_duration = lambda src, timeout=None: 20
        self.grabbed = []

        def grab(src, at, timeout=None):
            self.grabbed.append((at, timeout))
            return self.image

        detector.grab_frame = grab
        return detector

    def test_three_protocols_send_actual_image_and_correct_headers(self):
        for kind in ('openai', 'anthropic', 'gemini'):
            with self.subTest(kind=kind):
                result = self.reviewer(format=kind).review_image(self.image)
                self.assertEqual(result['verdict'], 'pass')
                path, headers, body = Provider.requests[-1]
                headers = {key.lower(): value for key, value in headers.items()}
                encoded = json.dumps(body)
                self.assertNotIn(KEY, encoded)
                self.assertNotIn(KEY, path)
                if kind == 'openai':
                    self.assertEqual(path, '/v1/chat/completions')
                    self.assertEqual(headers.get('authorization'), 'Bearer ' + KEY)
                    self.assertTrue(body['messages'][1]['content'][1]['image_url']['url'].startswith('data:image/jpeg;base64,/9j/'))
                elif kind == 'anthropic':
                    self.assertEqual(path, '/v1/messages')
                    self.assertEqual(headers.get('x-api-key'), KEY)
                    self.assertEqual(headers.get('anthropic-version'), '2023-06-01')
                    self.assertEqual(body['messages'][0]['content'][1]['source']['media_type'], 'image/jpeg')
                else:
                    self.assertEqual(path, '/v1/models/test-vision:generateContent')
                    self.assertEqual(headers.get('x-goog-api-key'), KEY)
                    self.assertEqual(body['contents'][0]['parts'][1]['inlineData']['mimeType'], 'image/jpeg')

    def test_complete_endpoints_are_not_duplicated(self):
        for kind, endpoint in [('openai', '/v1/chat/completions'), ('anthropic', '/v1/messages'), ('gemini', '/v1beta/models/test-vision:generateContent')]:
            self.assertEqual(self.reviewer(format=kind, api_base=self.base + endpoint).endpoint, self.base + endpoint)

    def test_three_image_verdicts_keep_reason_model_and_precision(self):
        detector = self.detector()
        detector.load_image = lambda payload: self.image
        for score, expected in [(0, 'pass'), (0.7, 'review'), (0.9, 'block'), (0.84999, 'review')]:
            Provider.score = score
            result = detector.check({'engine': 'ai', 'ai': self.settings})
            self.assertEqual(result['engine'], 'ai')
            self.assertEqual(result['verdict'], expected)
            self.assertEqual(result['score'], score)
            self.assertTrue(result['reason'])
            self.assertEqual(result['model'], 'test-vision')
            self.assertEqual(result['detail']['ai']['reason'], result['reason'])

    def test_strict_json_rejects_false_success(self):
        bad = ['', 'text before {"score":0,"verdict":"pass","reason":"ok"}', '[]',
               '{"safe":true,"reason":"ok"}', '{"score":true,"verdict":"pass","reason":"ok"}',
               '{"score":"0","verdict":"pass","reason":"ok"}', '{"score":NaN,"verdict":"pass","reason":"ok"}',
               '{"score":1.1,"verdict":"block","reason":"ok"}', '{"score":0.9,"verdict":"pass","reason":"ok"}',
               '{"score":0,"verdict":"pass"}', '{"score":0,"verdict":"pass","reason":""}']
        for value in bad:
            with self.subTest(value=value), self.assertRaises(AIError):
                self.reviewer().parse_verdict(value)
        parsed = self.reviewer().parse_verdict('```json\n{"score":0.7,"verdict":"review","reason":"看不清"}\n```')
        self.assertEqual(parsed['verdict'], 'review')

    def test_refusal_bad_json_http_failure_and_redirect_never_pass_or_leak(self):
        for mode in ('refusal', 'bad-json', 'error', 'redirect'):
            Provider.mode = mode
            with self.subTest(mode=mode), self.assertRaises(AIError) as ctx:
                self.reviewer().review_image(self.image)
            self.assertNotIn(KEY, str(ctx.exception))
            self.assertNotIn('private provider body', str(ctx.exception))
        self.assertFalse(any(path == '/leak-target' for path, _, _ in Provider.requests))

    def test_reason_is_sanitized_and_bounded(self):
        result = self.reviewer().parse_verdict(json.dumps({'score': 0.7, 'verdict': 'review', 'reason': KEY + ' https://example.test/?private=1 ' + 'x' * 5000}))
        self.assertNotIn(KEY, result['reason'])
        self.assertNotIn('private=1', result['reason'])
        self.assertLessEqual(len(result['reason']), 2000)

    def test_invalid_settings_and_expired_deadline_do_not_request(self):
        for changes in ({'api_base': self.base + '?key=' + KEY}, {'api_base': 'file:///secret'},
                        {'model': ''}, {'format': 'unknown'}, {'timeout': True}, {'video_timeout': -1}):
            with self.subTest(changes=changes), self.assertRaises(AIError):
                self.reviewer(**changes)
        reviewer = AIReviewer(self.settings, deadline=time.monotonic() - 1)
        with self.assertRaises(AIError):
            reviewer.review_image(self.image)
        self.assertEqual(Provider.requests, [])

    def test_ai_video_checks_every_sample_even_after_enough_hits(self):
        detector = self.video_detector()
        Provider.sequence = [0.9, 0.9, 0.1, 0.2]
        result = detector.check_video({'engine': 'ai', 'ai': self.settings, 'interval': 5, 'max_frames': 4, 'hit_frames': 2})
        self.assertEqual(result['engine'], 'ai')
        self.assertEqual(result['verdict'], 'block')
        self.assertEqual((result['frames'], result['scored'], result['hits']), (4, 4, 2))
        self.assertEqual(len(Provider.requests), 4)
        self.assertEqual([at for at, _ in self.grabbed], detector.sample_times(20, 5, 4))
        self.assertTrue(result['shot'])
        self.assertTrue(result['detail']['ai']['reason'])
        self.assertNotIn(KEY, json.dumps(result))

    def test_ai_video_zero_scores_retain_first_reason(self):
        detector = self.video_detector()
        Provider.score = 0
        result = detector.check_video({'engine': 'ai', 'ai': self.settings, 'max_frames': 3})
        self.assertEqual(result['verdict'], 'pass')
        self.assertEqual(result['scored'], 3)
        self.assertEqual(result['detail']['ai']['model'], 'test-vision')
        self.assertTrue(result['detail']['ai']['reason'])

    def test_ai_video_single_hit_review_and_extreme_hit_block(self):
        for score, expected in ((0.9, 'review'), (0.99, 'block')):
            Provider.score = score
            result = self.video_detector().check_video({'engine': 'ai', 'ai': self.settings, 'max_frames': 1, 'hit_frames': 2})
            self.assertEqual(result['verdict'], expected)

    def test_ai_video_invalid_frame_result_aborts_job(self):
        Provider.mode = 'bad-json'
        with self.assertRaises(AIError):
            self.video_detector().check_video({'engine': 'ai', 'ai': self.settings})

    def test_ai_video_long_duration_goes_to_review_not_false_pass(self):
        detector = self.video_detector()
        result = detector.check_video({'engine': 'ai', 'ai': self.settings, 'max_duration': 10})
        self.assertEqual((result['engine'], result['verdict'], result['scored']), ('ai', 'review', 0))
        self.assertTrue(result['msg'])
        self.assertEqual(Provider.requests, [])

    def test_shared_video_budget_is_not_reset_for_each_frame(self):
        instances = []

        class BudgetReviewer:
            def __init__(self, *args):
                instances.append(self)
                self.video_timeout, self.count = 60, 0

            def remaining(self):
                if self.count >= 2:
                    raise AIError('AI 视频检测已超过总时间限制')
                return 5

            def review_image(self, image):
                self.count += 1
                return {'score': 0, 'verdict': 'pass', 'reason': 'mock', 'model': 'test', 'format': 'openai', 'ms': 0}

        detector = self.video_detector()
        with mock.patch.object(server, 'AIReviewer', BudgetReviewer), self.assertRaises(AIError):
            detector.check_video({'engine': 'ai', 'ai': self.settings, 'max_frames': 4})
        self.assertEqual(len(instances), 1)
        self.assertEqual(instances[0].count, 2)
        self.assertTrue(all(timeout <= 5 for _, timeout in self.grabbed))

    def test_local_model_video_keeps_original_early_stop(self):
        detector = self.video_detector()
        calls = []

        class Model:
            name = 'local'
            def run(self, image):
                calls.append(image)
                return 0.9, {'rating': 0.9}

        detector.models = [Model()]
        result = detector.check_video({'max_frames': 4, 'hit_frames': 2})
        self.assertEqual((result['verdict'], result['scored'], len(calls)), ('block', 2, 2))

    def test_queue_error_result_and_callback_have_ai_engine_without_credentials(self):
        callback = []

        class Broken:
            def check_video(self, payload):
                raise RuntimeError(KEY)

        captured = io.StringIO()
        with mock.patch.object(server.VideoJobs, '_callback', lambda self, *args: callback.append(args)), contextlib.redirect_stderr(captured):
            jobs = server.VideoJobs(Broken(), {'video': {'workers': 1}})
            job_id = jobs.submit({'engine': 'ai', 'ai': self.settings, 'callback': 'http://local.invalid/cb'})
            jobs.queue.join()
        item = jobs.get(job_id)
        self.assertEqual(item['engine'], 'ai')
        self.assertEqual(item['status'], 'error')
        self.assertEqual(item['result']['engine'], 'ai')
        self.assertEqual(callback[0][3]['engine'], 'ai')
        self.assertNotIn(KEY, json.dumps(item))
        self.assertNotIn(KEY, json.dumps(callback))
        self.assertNotIn(KEY, captured.getvalue())

    def http_service(self, detector):
        httpd = ThreadingHTTPServer(('127.0.0.1', 0), server.Handler)
        httpd.token = 'LOCAL-TEST-TOKEN'
        httpd.detector = detector
        with mock.patch.object(server.VideoJobs, '_callback', lambda *args: None):
            httpd.jobs = server.VideoJobs(detector, {})
        # Do not let a completed test callback make real requests.
        httpd.jobs._callback = lambda *args: None
        threading.Thread(target=httpd.serve_forever, daemon=True).start()
        self.addCleanup(httpd.server_close)
        self.addCleanup(httpd.shutdown)
        return httpd, 'http://127.0.0.1:%d' % httpd.server_port

    def service_request(self, base, path, payload=None, authed=True):
        headers = {'Content-Type': 'application/json'}
        if authed:
            headers['X-Auth-Token'] = 'LOCAL-TEST-TOKEN'
        body = json.dumps(payload).encode() if payload is not None else None
        request = urllib.request.Request(base + path, data=body, headers=headers)
        with urllib.request.urlopen(request, timeout=5) as response:
            return json.load(response)

    def test_health_only_advertises_ai_capability_and_never_credentials(self):
        _, base = self.http_service(self.detector())
        health = self.service_request(base, '/health', authed=False)
        self.assertEqual(health['ai'], {'version': 1, 'formats': ['openai', 'anthropic', 'gemini']})
        self.assertEqual(health['models'], [])
        self.assertNotIn(KEY, json.dumps(health))

    def test_real_http_image_route_and_failed_ai_keep_engine(self):
        detector = self.detector()
        detector.load_image = lambda payload: self.image
        _, base = self.http_service(detector)
        payload = {'engine': 'ai', 'ai': self.settings, 'path': '/not-sent-to-provider'}
        result = self.service_request(base, '/check', payload)
        self.assertEqual((result['engine'], result['verdict']), ('ai', 'pass'))
        self.assertNotIn('/not-sent-to-provider', json.dumps(Provider.requests))
        Provider.mode = 'bad-json'
        with self.assertRaises(urllib.error.HTTPError) as ctx:
            self.service_request(base, '/check', payload)
        error = json.load(ctx.exception)
        self.assertEqual(error['engine'], 'ai')
        self.assertFalse(error['ok'])
        self.assertNotIn(KEY, json.dumps(error))

    def test_real_http_video_submit_result_engine_and_actual_frame_count(self):
        detector = self.video_detector()
        detector.video_enabled = True
        httpd, base = self.http_service(detector)
        result = self.service_request(base, '/check_video', {'engine': 'ai', 'ai': self.settings, 'max_frames': 3})
        self.assertEqual(result['engine'], 'ai')
        httpd.jobs.queue.join()
        result = self.service_request(base, '/result?job=' + result['job'])
        self.assertEqual((result['engine'], result['status'], result['scored']), ('ai', 'done', 3))
        self.assertNotIn(KEY, json.dumps(result))

    def test_real_http_rejects_unauthenticated_or_nonobject_requests(self):
        _, base = self.http_service(self.detector())
        for payload, authed, expected in [({'engine': 'ai', 'ai': self.settings}, False, 403), ([], True, 400)]:
            with self.subTest(code=expected), self.assertRaises(urllib.error.HTTPError) as ctx:
                self.service_request(base, '/check', payload, authed)
            self.assertEqual(ctx.exception.code, expected)

    @unittest.skipUnless(shutil.which('ffmpeg'), 'ffmpeg is not installed')
    def test_real_ffmpeg_short_video_sends_all_four_extracted_frames(self):
        with tempfile.TemporaryDirectory(prefix='pan-ai-video-') as folder:
            video = os.path.join(folder, 'sample.mp4')
            subprocess.run([shutil.which('ffmpeg'), '-nostdin', '-loglevel', 'error', '-f', 'lavfi',
                            '-i', 'testsrc=size=96x64:rate=10', '-t', '12', '-c:v', 'mpeg4', '-q:v', '5', video],
                           check=True, timeout=20, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            with contextlib.redirect_stderr(io.StringIO()):
                detector = server.Detector({'models': [], 'video': {'enabled': True}, 'log_requests': False})
            Provider.sequence = [0.1, 0.7, 0.1, 0.9]
            result = detector.check_video({'engine': 'ai', 'ai': self.settings, 'path': video,
                                           'interval': 1, 'max_frames': 4, 'hit_frames': 2})
            self.assertEqual((result['frames'], result['scored'], len(Provider.requests)), (4, 4, 4))
            self.assertEqual(result['verdict'], 'review')
            self.assertEqual(result['hits'], 1)
            self.assertTrue(result['shot'])
            self.assertNotIn(folder, json.dumps(Provider.requests))


if __name__ == '__main__':
    unittest.main()
