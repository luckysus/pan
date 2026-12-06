"""Hybrid policy tests using real single-engine implementations and offline AI."""
import contextlib
import io
import json
import unittest
from unittest import mock

import server
import test_ai
from test_ai import Provider, KEY


class LocalModel:
    name = 'local-test'
    kind = 'mock'
    size = (32, 24)

    def __init__(self, scores=None, broken=False, calls=None):
        self.scores = list(scores or [0.1])
        self.broken = broken
        self.calls = calls if calls is not None else []

    def run(self, image):
        self.calls.append('self')
        if self.broken:
            raise RuntimeError(KEY + ' /private/path')
        score = self.scores.pop(0) if len(self.scores) > 1 else self.scores[0]
        return score, {'nsfw': score}


class HybridTests(unittest.TestCase):
    setUpClass = classmethod(test_ai.AITests.setUpClass.__func__)
    tearDownClass = classmethod(test_ai.AITests.tearDownClass.__func__)
    setUp = test_ai.AITests.setUp
    detector = test_ai.AITests.detector
    video_detector = test_ai.AITests.video_detector
    http_service = test_ai.AITests.http_service
    service_request = test_ai.AITests.service_request

    def image_detector(self, score=0.1):
        detector = self.detector()
        detector.load_image = lambda payload: self.image
        detector.models = [LocalModel([score])]
        return detector

    def payload(self, **extra):
        return {'engine': 'hybrid', 'ai': self.settings, 'block': .85, 'review': .6,
                'local': {'block': .85, 'review': .6}, **extra}

    def test_nine_image_risk_pairs_strict_merge_and_stage_contract(self):
        scores = [(0.1, 'pass'), (.7, 'review'), (.9, 'block')]
        rank = {'pass': 0, 'review': 1, 'block': 2}
        for local, local_verdict in scores:
            for ai, ai_verdict in scores:
                with self.subTest(local=local_verdict, ai=ai_verdict):
                    Provider.score = ai
                    before = len(Provider.requests)
                    result = self.image_detector(local).check(self.payload())
                    self.assertEqual(result['engine'], 'hybrid')
                    self.assertIs(result['ok'], True)
                    self.assertEqual(result['score'], max(local, ai))
                    self.assertEqual(result['verdict'], max((local_verdict, ai_verdict), key=rank.get))
                    self.assertEqual(len(Provider.requests), before + 1)
                    for engine, verdict in [('self', local_verdict), ('ai', ai_verdict)]:
                        stage = result['checks'][engine]
                        self.assertIs(stage['ok'], True)
                        self.assertEqual((stage['engine'], stage['verdict']), (engine, verdict))
                        self.assertTrue(stage['reason'])

    def test_local_image_thresholds_are_independent_and_local_runs_first(self):
        detector = self.image_detector(.7)
        calls = []
        detector.models = [LocalModel([.7], calls=calls)]
        original = server.AIReviewer.review_image

        def ai_call(reviewer, image):
            calls.append('ai')
            return original(reviewer, image)

        Provider.score = .7
        with mock.patch.object(server.AIReviewer, 'review_image', ai_call):
            result = detector.check(self.payload(local={'block': .65, 'review': .5}))
        self.assertEqual(calls, ['self', 'ai'])
        self.assertEqual(result['checks']['self']['verdict'], 'block')
        self.assertEqual(result['checks']['ai']['verdict'], 'review')
        self.assertEqual(result['verdict'], 'block')

    def test_local_image_threshold_boundary_keeps_original_precision(self):
        detector = self.image_detector(.84999)
        result = detector.check(self.payload())
        self.assertEqual(result['checks']['self']['score'], .84999)
        self.assertEqual(result['checks']['self']['verdict'], 'review')
        original = detector.check({'engine': 'self'})
        self.assertEqual(original['score'], .85, 'Standalone self contract stays unchanged')

    def test_missing_or_partial_local_models_never_claim_pass_and_ai_still_runs(self):
        for models in ([], [LocalModel([.1]), LocalModel(broken=True)], [LocalModel([float('nan')])]):
            detector = self.image_detector()
            detector.models = models
            before = len(Provider.requests)
            captured = io.StringIO()
            with contextlib.redirect_stderr(captured):
                result = detector.check(self.payload())
            self.assertIs(result['checks']['self']['ok'], False)
            self.assertEqual(result['checks']['self']['verdict'], 'review')
            self.assertEqual(result['checks']['ai']['verdict'], 'pass')
            self.assertEqual(result['verdict'], 'review')
            self.assertEqual(len(Provider.requests), before + 1)
            self.assertNotIn(KEY, json.dumps(result) + captured.getvalue())
        Provider.score = .9
        detector.models = []
        self.assertEqual(detector.check(self.payload())['verdict'], 'block')

    def test_failed_ai_never_overrides_local_block_or_allows_release(self):
        Provider.mode = 'refusal'
        for score, expected in [(.1, 'review'), (.9, 'block')]:
            result = self.image_detector(score).check(self.payload())
            self.assertIs(result['checks']['ai']['ok'], False)
            self.assertEqual(result['checks']['ai']['verdict'], 'review')
            self.assertEqual(result['verdict'], expected)
            self.assertNotIn(KEY, json.dumps(result))

    def test_partly_loaded_model_configuration_does_not_claim_complete_pass(self):
        with contextlib.redirect_stderr(io.StringIO()):
            detector = server.Detector({'models': [{'path': '/missing/model.onnx', 'name': 'missing'}],
                                        'video': {'enabled': False}, 'log_requests': False})
        detector.models = [LocalModel()]
        detector.load_image = lambda payload: self.image
        result = detector.check(self.payload())
        self.assertIs(result['checks']['self']['ok'], False)
        self.assertIs(result['checks']['ai']['ok'], True)
        self.assertEqual(result['verdict'], 'review')

    def test_video_keeps_independent_hits_and_uses_deciding_stage_evidence(self):
        detector = self.video_detector()
        detector.models = [LocalModel([.9, .1, .1, .1])]
        Provider.sequence = [.1, .9, .1, .1]
        result = detector.check_video(self.payload(interval=5, max_frames=4, hit_frames=2))
        self.assertEqual(result['verdict'], 'review')
        self.assertEqual(result['hits'], 1, 'local+AI hits must never be summed')
        self.assertEqual(result['scored'], 4)
        self.assertEqual(result['checks']['self']['hits'], 1)
        self.assertEqual(result['checks']['ai']['hits'], 1)
        self.assertEqual(result['hit_at'], result['checks']['self']['hit_at'])
        self.assertEqual(result['shot'], result['checks']['self']['shot'])

    def test_video_local_block_does_not_skip_ai_frames_and_ai_can_decide(self):
        for local_scores, ai_scores, deciding in [([.9, .9], [.1, .1, .1, .1], 'self'),
                                                  ([.1], [.99, .99, .1, .1], 'ai')]:
            Provider.requests = []
            detector = self.video_detector()
            detector.models = [LocalModel(local_scores)]
            Provider.sequence = list(ai_scores)
            result = detector.check_video(self.payload(max_frames=4, hit_frames=2))
            self.assertEqual(result['verdict'], 'block')
            self.assertEqual(len(Provider.requests), 4)
            self.assertEqual(result['checks']['ai']['scored'], 4)
            for field in ('frames', 'scored', 'hits', 'hit_at', 'shot', 'duration'):
                self.assertEqual(result[field], result['checks'][deciding][field])

    def test_video_failure_and_long_duration_preserve_complete_stage_contract(self):
        detector = self.video_detector()
        detector.models = [LocalModel([.9, .9])]
        Provider.mode = 'bad-json'
        result = detector.check_video(self.payload(max_frames=4))
        self.assertEqual(result['verdict'], 'block')
        self.assertIs(result['checks']['ai']['ok'], False)
        self.assertEqual(result['checks']['self']['scored'], 2)
        Provider.mode = 'normal'
        result = detector.check_video(self.payload(max_duration=10))
        self.assertEqual(result['verdict'], 'review')
        self.assertEqual(result['scored'], 0)
        for stage in result['checks'].values():
            self.assertTrue(stage['ok'])
            self.assertTrue(stage['reason'])
            self.assertEqual(stage['frames'], 0)

    def test_http_health_image_and_video_keep_hybrid_engine_and_both_checks(self):
        detector = self.video_detector()
        detector.video_enabled = True
        detector.load_image = lambda payload: self.image
        detector.models = [LocalModel()]
        httpd, base = self.http_service(detector)
        self.assertIs(self.service_request(base, '/health', authed=False)['hybrid'], True)
        image = self.service_request(base, '/check', self.payload())
        self.assertEqual((image['engine'], image['verdict']), ('hybrid', 'pass'))
        submitted = self.service_request(base, '/check_video', self.payload(max_frames=4))
        self.assertEqual(submitted['engine'], 'hybrid')
        httpd.jobs.queue.join()
        result = self.service_request(base, '/result?job=' + submitted['job'])
        self.assertEqual((result['engine'], result['status'], result['verdict']), ('hybrid', 'done', 'pass'))
        self.assertEqual(set(result['checks']), {'self', 'ai'})
        self.assertEqual(result['checks']['ai']['scored'], 4)

    def test_queue_unexpected_errors_and_callbacks_keep_hybrid_without_secret(self):
        callback = []

        class Broken:
            def check_video(self, payload):
                raise RuntimeError(KEY)

        captured = io.StringIO()
        with mock.patch.object(server.VideoJobs, '_callback', lambda self, *args: callback.append(args)), contextlib.redirect_stderr(captured):
            jobs = server.VideoJobs(Broken(), {})
            job = jobs.submit(self.payload())
            jobs.queue.join()
        item = jobs.get(job)
        self.assertEqual((item['engine'], item['status'], item['result']['engine']), ('hybrid', 'error', 'hybrid'))
        self.assertEqual(callback[0][3]['engine'], 'hybrid')
        self.assertNotIn(KEY, json.dumps(item) + json.dumps(callback) + captured.getvalue())

    def test_successful_queue_callback_contains_both_stages(self):
        detector = self.video_detector()
        detector.models = [LocalModel()]
        callback = []
        with mock.patch.object(server.VideoJobs, '_callback', lambda self, *args: callback.append(args)):
            jobs = server.VideoJobs(detector, {})
            job = jobs.submit(self.payload(max_frames=4))
            jobs.queue.join()
        self.assertEqual(callback[0][0:3], (None, job, 'done'))
        self.assertEqual(callback[0][3]['engine'], 'hybrid')
        self.assertEqual(callback[0][3]['checks']['ai']['scored'], 4)
        self.assertEqual(callback[0][3]['checks']['self']['scored'], 4)

    def test_hybrid_keeps_single_ai_video_budget_across_all_frames(self):
        instances = []

        class BudgetReviewer:
            def __init__(self, *args):
                instances.append(self)
                self.video_timeout, self.count = 60, 0

            def remaining(self):
                if self.count >= 2:
                    raise server.AIError('AI 视频检测已超过总时间限制')
                return 5

            def review_image(self, image):
                self.count += 1
                return {'score': .1, 'verdict': 'pass', 'reason': 'mock', 'model': 'test'}

        detector = self.video_detector()
        detector.models = [LocalModel()]
        with mock.patch.object(server, 'AIReviewer', BudgetReviewer):
            result = detector.check_video(self.payload(max_frames=4))
        self.assertEqual(len(instances), 1)
        self.assertEqual(instances[0].count, 2)
        self.assertEqual(result['checks']['self']['verdict'], 'pass')
        self.assertIs(result['checks']['ai']['ok'], False)
        self.assertEqual(result['verdict'], 'review')


if __name__ == '__main__':
    unittest.main()
