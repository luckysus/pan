<?php
// Offline production PHP contract: no real provider, database, queue or user files.
if(PHP_SAPI !== 'cli')exit;
$scratch = sys_get_temp_dir().'/pan-ai-regression-'.bin2hex(random_bytes(5));
mkdir($scratch);
define('SYSTEM_ROOT', $scratch.'/');
require dirname(__DIR__, 2).'/includes/functions.php';
$checks = 0;
function ai_check($condition, $label){
	global $checks;
	if(!$condition)throw new RuntimeException($label);
	$checks++;
}
function ai_rejects($callback, $label){
	try{$callback();}catch(RuntimeException $error){ai_check(true, $label); return;}
	ai_check(false, $label);
}
class AIRegressionDB {
	public $calls = [];
	public $jobs = [];
	public function exec($sql, $params = []){$this->calls[] = [$sql, $params]; return 1;}
	public function getAll($sql, $params = []){$this->calls[] = [$sql, $params]; return strpos($sql, 'FROM `pre_greenjob`') !== false ? $this->jobs : [];}
	public function getRow($sql, $params = []){throw new RuntimeException('Unexpected file lookup: expired AI job must never resubmit');}
	public function changedFiles(){
		return array_values(array_filter($this->calls, function($one){return strpos($one[0], 'UPDATE `pre_file`') === 0;}));
	}
	public function logs(){
		return array_values(array_filter($this->calls, function($one){return strpos($one[0], 'INSERT INTO pre_greenlog') === 0;}));
	}
}
$key = 'DUMMY-OFFLINE-KEY-NOT-A-CREDENTIAL';
$conf = pan_ai_defaults() + ['green_check'=>'4', 'green_video'=>'1', 'videoreview'=>'0', 'green_notify'=>'0', 'green_video_shot'=>'0'];
$conf['green_ai_api'] = 'https://example.invalid/v1';
$conf['green_ai_model'] = 'test-vision';
$conf['green_ai_key'] = $key;
$DB = new AIRegressionDB;
$httpProcess = null;
try{
	ai_check(pan_ai_validate_settings(['green_check'=>'4'], $conf)['errors'] === [], 'Configured AI is valid');
	ai_check(pan_ai_validate_settings([], [])['errors'] === [], 'Old forms do not require AI setup');
	$kept = pan_ai_validate_settings(['green_ai_key'=>''], $conf);
	ai_check(!isset($kept['settings']['green_ai_key']), 'Blank key preserves saved secret');
	ai_check(pan_ai_validate_settings(['green_ai_key_clear'=>'1'], $conf)['settings']['green_ai_key'] === '', 'Key can be explicitly cleared');
	ai_check(!array_key_exists('green_ai_model', pan_ai_validate_settings(['green_ai_timeout'=>'40'], $conf)['settings']), 'Partial saves preserve other AI settings');
	foreach(['green_ai_format'=>['bad', []], 'green_ai_api'=>['file:///local', 'https://user:secret@example.invalid', 'https://example.invalid?key=test', 'https://example.invalid/#key'], 'green_ai_model'=>[str_repeat('a', 201), "model\ninvalid"], 'green_ai_timeout'=>['0', '121', '3.5'], 'green_ai_video_timeout'=>['29', '3601'], 'green_ai_max_tokens'=>['127', '4097'], 'green_ai_failopen'=>['yes', []], 'green_ai_prompt'=>[str_repeat('字', 8001)], 'green_ai_key'=>["key\r\nheader"]] as $setting=>$values){
		foreach($values as $value)ai_check((bool)pan_ai_validate_settings([$setting=>$value], $conf)['errors'], 'Reject malformed '.$setting);
	}
	foreach([['0.6','0.6'], ['0.1','0.8'], ['1.1','0.6'], ['0.8','-0.1'], ['NaN','0.6']] as $pair){
		ai_check((bool)pan_ai_validate_settings(['green_ai_block'=>$pair[0], 'green_ai_review'=>$pair[1]], $conf)['errors'], 'Reject unordered thresholds');
	}
	$empty = $conf; $empty['green_ai_api'] = '';
	ai_check((bool)pan_ai_validate_settings(['green_check'=>'4'], $empty)['errors'], 'Enabling AI requires endpoint');
	ai_rejects(function()use($empty){pan_ai_payload($empty);}, 'Request cannot bypass settings validation');
	$payload = pan_ai_payload($conf);
	ai_check($payload['engine'] === 'ai' && $payload['ai']['api_key'] === $key && $payload['review'] === 0.6, 'Backend request contains selected AI engine and parameters');
	foreach([0=>'', 60=>'review', 90=>'block'] as $percent=>$expected){
		$score = $percent / 100;
		$answer = ['ok'=>true, 'engine'=>'ai', 'score'=>$score, 'verdict'=>$expected === '' ? 'pass' : $expected, 'reason'=>'实际图片判断', 'model'=>'test-vision'];
		$result = pan_ai_image_result($answer, $conf);
		ai_check($result['verdict'] === $expected && strpos($result['detail'], '实际图片判断') !== false, 'Image verdict and reason are preserved');
	}
	$answer = ['ok'=>true, 'engine'=>'ai', 'score'=>0.1, 'verdict'=>'pass', 'reason'=>'图片正常'];
	foreach([['engine'=>'self'], ['score'=>'0.1'], ['score'=>true], ['score'=>NAN], ['score'=>1.1], ['score'=>0.9], ['reason'=>''], ['verdict'=>'unknown'], ['ok'=>false]] as $bad){
		ai_rejects(function()use($answer,$bad,$conf){pan_ai_image_result(array_replace($answer, $bad), $conf);}, 'Invalid/old service results never pass');
	}
	$failure = pan_ai_image_failure($key, $conf);
	ai_check($failure['verdict'] === 'review' && $failure['error'] && strpos($failure['detail'], $key) === false, 'Image failure defaults to manual without secret');
	$conf['green_ai_failopen'] = '1';
	ai_check(pan_ai_image_failure('timeout', $conf)['verdict'] === '', 'Explicit fail-open is respected');
	$conf['green_ai_failopen'] = '0';
	ai_check(strpos(pan_ai_redact('Bearer token123 ?key=hidden '.$key.' data:image/jpeg;base64,AAAA', $conf), $key) === false, 'Provider and service secrets are redacted');
	ai_check(pan_ai_job_id('ai:job123') === 'job123' && pan_ai_job_store('job123', true) === 'ai:job123', 'Job marker remains server-side');
	ai_check(pan_ai_job_id('legacy123') === 'legacy123' && pan_ai_video_engine('legacy123') === 'self-video', 'Existing jobs keep original engine');
	foreach([3,4] as $engine){$conf['green_check'] = $engine; ai_check(pan_ai_video_enabled($conf), 'Both video engines accepted');}
	$conf['green_check'] = 1; ai_check(!pan_ai_video_enabled($conf), 'Cloud image engine does not enable local video');
	$conf['green_check'] = 4;
	$video = ['ok'=>true, 'engine'=>'ai', 'score'=>0.1, 'verdict'=>'pass', 'frames'=>4, 'scored'=>4, 'hits'=>0, 'detail'=>['ai'=>['reason'=>'每帧正常', 'model'=>'test-vision']]];
	ai_check(pan_ai_video_valid($video), 'Complete AI video accepted');
	foreach([['ok'=>false], ['engine'=>'self'], ['frames'=>3], ['scored'=>0], ['scored'=>'4'], ['hits'=>5], ['hits'=>-1], ['score'=>'0.1'], ['detail'=>[]], ['verdict'=>'unknown']] as $bad){
		ai_check(!pan_ai_video_valid(array_replace($video, $bad)), 'Incomplete or invalid video fails contract');
	}
	$skipped = array_replace($video, ['score'=>0, 'verdict'=>'review', 'frames'=>0, 'scored'=>0, 'hits'=>0, 'detail'=>[], 'msg'=>'视频过长，转人工']);
	ai_check(pan_ai_video_valid($skipped), 'Explicit duration skip is review, not error/pass');
	$job = ['id'=>12, 'file_id'=>34, 'job'=>'ai:job123', 'hash'=>md5('same-content'), 'name'=>'video.mp4', 'type'=>'mp4', 'uid'=>1, 'ip'=>'127.0.0.1'];
	foreach(['pass','review','block'] as $verdict){
		$DB->calls = [];
		$result = $video; $result['verdict'] = $verdict;
		apply_video_verdict($job, $result);
		$updates = $DB->changedFiles(); $logs = $DB->logs();
		ai_check($logs[0][1][':engine'] === 'ai-video' && $logs[0][1][':verdict'] === $verdict, 'Video records selected engine/verdict');
		ai_check($verdict === 'review' ? !$updates : count($updates) === 1, 'Video only changes state when verdict is final');
		if($updates)ai_check($updates[0][1][':hash'] === $job['hash'] && strpos($updates[0][0], 'WHERE `hash`=:hash') !== false, 'All same-content files finalize together');
	}
	foreach([[], ['verdict'=>'pass','score'=>0,'engine'=>'self']] as $invalid){
		$DB->calls = []; apply_video_verdict($job, $invalid);
		ai_check(!$DB->changedFiles() && $DB->logs()[0][1][':verdict'] === 'error', 'Old service/missing AI result stays pending and logs error');
	}
	$DB->calls = []; $conf['videoreview'] = 1; apply_video_verdict($job, $video);
	ai_check(!$DB->changedFiles(), 'AI cannot bypass all-video manual-review setting');
	$conf['videoreview'] = 0; $conf['green_ai_failopen'] = 1; $DB->calls = [];
	apply_video_verdict($job, []);
	ai_check(count($DB->changedFiles()) === 1 && $DB->logs()[0][1][':verdict'] === 'error', 'Explicit fail-open logs error while releasing');
	$conf['green_ai_failopen'] = 0; $DB->calls = [];
	green_video_give_up(12, $job['hash'], 'mp4', [], $key, 'ai-video');
	ai_check(!$DB->changedFiles() && strpos($DB->logs()[0][1][':detail'], $key) === false, 'Unavailable AI keeps manual status and redacts error');
	$DB->calls = []; green_video_give_up(12, $job['hash'], 'mp4', [], 'ffmpeg unavailable');
	ai_check(count($DB->changedFiles()) === 1, 'Existing local-engine unavailable behavior is preserved');
	ai_check(in_array('green_ai_api', admin_setting_keys(), true) && in_array('green_ai_video_timeout', admin_setting_keys(), true), 'New settings are included in the save allowlist');
	// Hybrid: independent stage contracts and conservative risk merging.
	function hybrid_stage($engine, $score, $verdict, $ok = true){
		return ['ok'=>$ok, 'engine'=>$engine, 'score'=>$score, 'verdict'=>$verdict, 'reason'=>str_repeat($engine === 'self' ? '本机依据' : 'AI依据', 40), 'frames'=>4, 'scored'=>4, 'hits'=>$verdict === 'block' ? 2 : 0, 'hit_at'=>$engine === 'self' ? 2 : 8, 'shot'=>''];
	}
	function hybrid_response($self, $ai){
		$rank = ['pass'=>0, 'review'=>1, 'block'=>2];
		$winner = $rank[$ai['verdict']] > $rank[$self['verdict']] || ($ai['verdict'] === $self['verdict'] && $ai['score'] > $self['score']) ? $ai : $self;
		return array_replace($winner, ['ok'=>true, 'engine'=>'hybrid', 'score'=>max($self['score'], $ai['score']), 'checks'=>['self'=>$self, 'ai'=>$ai]]);
	}
	$conf['green_check'] = 5;
	$conf['green_self_block'] = 0.85; $conf['green_self_review'] = 0.6;
	ai_check(pan_ai_video_enabled($conf) && pan_ai_request_engine($conf) === 'hybrid', 'Hybrid video enabled independently');
	$hyPayload = pan_ai_hybrid_payload($conf);
	ai_check($hyPayload['engine'] === 'hybrid' && $hyPayload['local'] === ['block'=>0.85, 'review'=>0.6] && $hyPayload['ai'] === $payload['ai'], 'Hybrid payload preserves AI protocol and local thresholds');
	ai_check(pan_ai_job_store('abc', 'hybrid') === 'hy:abc' && pan_ai_job_id('hy:abc') === 'abc' && pan_ai_video_engine('hy:abc') === 'hybrid-video', 'Hybrid marker round-trips without changing legacy jobs');
	foreach([['pass',0.1], ['review',0.7], ['block',0.9]] as $left){
		foreach([['pass',0.2], ['review',0.8], ['block',0.95]] as $right){
			$hy = hybrid_response(hybrid_stage('self', $left[1], $left[0]), hybrid_stage('ai', $right[1], $right[0]));
			$normalized = pan_ai_hybrid_result($hy, $conf);
			ai_check($normalized['verdict'] === $hy['verdict'] && !$normalized['error'], 'All hybrid image risk combinations merge correctly');
			$normalized = pan_ai_hybrid_result($hy, $conf, true);
			ai_check($normalized['verdict'] === $hy['verdict'] && $normalized['scored'] === 4 && !$normalized['error'], 'Hybrid video does not sum stages');
			ai_check(strpos($normalized['detail_text'], '本机 ') !== false && strpos($normalized['detail_text'], 'AI ') !== false && mb_strlen($normalized['detail_text'], 'UTF-8') <= 240, 'Both stage summaries survive bounded logging');
		}
	}
	$passSelf = hybrid_stage('self', 0.5, 'pass'); $failedAI = hybrid_stage('ai', 0, 'review', false);
	$hy = hybrid_response($passSelf, $failedAI);
	ai_check(pan_ai_hybrid_result($hy, $conf)['verdict'] === 'review' && pan_ai_hybrid_result($hy, $conf)['score'] === 0.5, 'Stage error forces review while top score remains max');
	$conf['green_ai_failopen'] = 1;
	ai_check(pan_ai_hybrid_image_result($hy, $conf)['verdict'] === 'review', 'AI-only fail-open cannot release a hybrid failure');
	$blocked = hybrid_response(hybrid_stage('self', 0.9, 'block'), $failedAI);
	ai_check(pan_ai_hybrid_image_result($blocked, $conf)['verdict'] === 'block' && !pan_ai_hybrid_image_result($blocked, $conf)['error'], 'Known local block survives AI error');
	$failedOuter = $blocked; $failedOuter['status'] = 'error';
	ai_check(pan_ai_hybrid_video_block($failedOuter, $conf), 'Outer error does not discard a verified hybrid block');
	ai_check(pan_ai_video_engine(['job'=>'legacy-job'], ['engine'=>'hybrid']) === 'self-video', 'Existing local job engine remains authoritative');
	foreach([['verdict'=>[]], ['score'=>true], ['ok'=>'true'], ['engine'=>'wrong'], ['reason'=>''], ['score'=>NAN]] as $malformed){
		$badHybrid = hybrid_response($passSelf, hybrid_stage('ai', 0.2, 'pass'));
		$badHybrid['checks']['ai'] = array_replace($badHybrid['checks']['ai'], $malformed);
		ai_check(pan_ai_hybrid_image_result($badHybrid, $conf)['verdict'] === 'review', 'Malformed hybrid stage never passes');
	}
	$missing = $hy; unset($missing['checks']['ai']);
	ai_check(pan_ai_hybrid_image_result($missing, $conf)['verdict'] === 'review', 'Missing second stage never passes');
	foreach([[], $video, ['engine'=>'hybrid','ok'=>true,'score'=>0,'verdict'=>'pass'], array_replace($hy, ['engine'=>'self'])] as $old){
		ai_check(pan_ai_hybrid_image_result($old, $conf)['verdict'] === 'review', 'Old or incompatible detector cannot bypass hybrid');
	}
	$bothPass = hybrid_response(hybrid_stage('self', 0.1, 'pass'), hybrid_stage('ai', 0.2, 'pass'));
	$contradiction = $bothPass; $contradiction['verdict'] = 'block';
	ai_check(pan_ai_hybrid_image_result($contradiction, $conf)['verdict'] === 'review', 'Inconsistent top verdict cannot falsely pass or block');
	$hyJob = $job; $hyJob['job'] = 'hy:job123';
	$DB->calls = []; apply_video_verdict($hyJob, $blocked);
	ai_check(count($DB->changedFiles()) === 1 && $DB->logs()[0][1][':verdict'] === 'block' && $DB->logs()[0][1][':engine'] === 'hybrid-video', 'Hybrid known block changes all matching files and stays block in log');
	$DB->calls = []; apply_video_verdict($hyJob, $hy);
	ai_check(!$DB->changedFiles() && $DB->logs()[0][1][':verdict'] === 'error', 'Hybrid error never releases pending video');
	$DB->calls = []; green_video_give_up(12, $job['hash'], 'mp4', [], 'hybrid unavailable', 'hybrid-video');
	ai_check(!$DB->changedFiles(), 'Hybrid unavailable ignores single-AI fail-open');
	$conf['green_check'] = 4; $conf['green_ai_failopen'] = 0;
	// Real HTTP polling against a local 404 fixture; never call a real provider.
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
	if(!$socket)throw new RuntimeException('Cannot bind local regression fixture');
	$address = stream_socket_get_name($socket, false); fclose($socket);
	file_put_contents($scratch.'/fixture.php', '<?php file_put_contents(__DIR__."/requests.txt", "request\\n", FILE_APPEND); header("Content-Type: application/json"); if($_SERVER["REQUEST_METHOD"] === "POST"){ $body=json_decode(file_get_contents("php://input"),true); file_put_contents(__DIR__."/payload.json",json_encode($body)); echo strpos($_SERVER["REQUEST_URI"],"check_video")!==false ? json_encode(["ok"=>true,"engine"=>$body["engine"]??"self","job"=>"fixturejob"]) : file_get_contents(__DIR__."/result.json"); }else{http_response_code(404); echo json_encode(["ok"=>false,"msg"=>"job not found"]);}');
	$httpProcess = proc_open([PHP_BINARY, '-S', $address, $scratch.'/fixture.php'], [['pipe','r'], ['file',$scratch.'/http.log','a'], ['file',$scratch.'/http.log','a']], $pipes, $scratch);
	if(!is_resource($httpProcess))throw new RuntimeException('Cannot start local regression fixture');
	fclose($pipes[0]);
	$ready = false;
	for($attempt=0; $attempt<60; $attempt++){
		$probe = @stream_socket_client('tcp://'.$address, $errno, $error, 0.05);
		if($probe){fclose($probe); $ready = true; break;}
		usleep(50000);
	}
	ai_check($ready, 'Local HTTP polling fixture started');
	$conf['green_self_api'] = 'http://'.$address;
	$conf['green_video_timeout'] = 1;
	$live = $job + ['addtime'=>date('Y-m-d H:i:s'), 'tries'=>0];
	$DB->jobs = [$live]; $DB->calls = [];
	ai_check(green_video_poll() === 0, 'Unexpired missing AI result remains retryable');
	ai_check(count(file($scratch.'/requests.txt')) === 1, 'Poll actually received a local HTTP 404');
	$reset = array_values(array_filter($DB->calls, function($one){return isset($one[1][':job']);}));
	ai_check($reset && $reset[0][1][':job'] === 'ai:', '404 retry preserves the AI engine marker');
	foreach(['ai:', 'ai:job-gone'] as $pendingId){
		$expired = $live; $expired['job'] = $pendingId; $expired['addtime'] = date('Y-m-d H:i:s', time()-120);
		$DB->jobs = [$expired]; $DB->calls = [];
		ai_check(green_video_poll() === 1, 'Expired AI job finalizes before submission/polling');
		ai_check(count(file($scratch.'/requests.txt')) === 1, 'Expired AI jobs never issue another HTTP request');
		ai_check(!$DB->changedFiles() && $DB->logs()[0][1][':verdict'] === 'error', 'Expired AI stays manual and logs error');
		$finished = array_filter($DB->calls, function($one){return strpos($one[0], 'SET `status`=3') !== false;});
		ai_check(count($finished) === 1, 'Expired AI retry is marked closed');
	}
	$conf['green_ai_failopen'] = 1; $DB->calls = [];
	ai_check(green_video_poll() === 1 && count($DB->changedFiles()) === 1, 'Explicit fail-open also applies to expired AI jobs');
	$conf['apiurl'] = 'https://example.invalid/'; $siteurl = $conf['apiurl'];
	$conf['green_video_block'] = 0.88; $conf['green_video_review'] = 0.55;
	$submitted = checkVideo_submit($job['hash'], 'mp4', ['path'=>'offline-video.mp4'], 'dummy', 'hybrid');
	$sent = json_decode(file_get_contents($scratch.'/payload.json'), true);
	ai_check($submitted['job'] === 'fixturejob' && $sent['engine'] === 'hybrid' && $sent['ai']['api_key'] === $key, 'Explicit hybrid queue request retains engine after settings switch');
	ai_check($sent['block'] === 0.88 && $sent['review'] === 0.55 && $sent['max_frames'] === 40, 'Hybrid video keeps existing common thresholds and frame count');
	$conf['green_check'] = 5; file_put_contents($scratch.'/result.json', json_encode($bothPass));
	$checked = checkImage_ai('offline', ['path'=>'offline-image.jpg']);
	$sent = json_decode(file_get_contents($scratch.'/payload.json'), true);
	ai_check($checked['verdict'] === '' && $sent['engine'] === 'hybrid' && isset($sent['local']['block']), 'Real image bridge sends serial hybrid payload and accepts both passes');
	$expired['job'] = 'hy:'; $DB->jobs = [$expired]; $DB->calls = [];
	ai_check(green_video_poll() === 1 && !$DB->changedFiles(), 'Expired hybrid empty job stays manual even with AI fail-open');
	$live['job'] = 'hy:gone'; $DB->jobs = [$live]; $DB->calls = [];
	green_video_poll();
	$reset = array_values(array_filter($DB->calls, function($one){return isset($one[1][':job']);}));
	ai_check($reset && $reset[0][1][':job'] === 'hy:', '404 reset preserves hybrid original engine');
	echo "PASS: $checks AI PHP configuration, image/video verdict and safe-finalization checks; no real API/DB.\n";
}finally{
	if(is_resource($httpProcess)){proc_terminate($httpProcess); proc_close($httpProcess);}
	$stamp = layout_cache_stamp_file(); if(is_file($stamp))unlink($stamp);
	foreach(['log.txt','fixture.php','http.log','requests.txt','payload.json','result.json'] as $file){if(is_file($scratch.'/'.$file))unlink($scratch.'/'.$file);}
	rmdir($scratch);
}
