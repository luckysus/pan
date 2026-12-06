<?php
// Shared AI settings form. Credentials are never rendered back into the page.
if(!defined('IN_ADMIN'))exit();
include_once SYSTEM_ROOT.'ai_moderation.php';
$green_ai = pan_ai_settings($conf);
$green_ai_h = function($key){
	global $green_ai;
	return htmlspecialchars((string)$green_ai[$key], ENT_QUOTES, 'UTF-8');
};
?>
<div id="green_ai" class="green-ai-settings" style="<?php echo !in_array((string)$conf['green_check'], ['4','5'], true) ? 'display:none;' : ''; ?>">
  <section class="green-sec">
    <h3 class="green-sec-h">AI 视觉接口<small>图片和视频实际画面会发送到这里配置的 AI 服务</small></h3>
    <div class="green-grid">
      <div class="green-f">
        <label for="greenAiFormat">接口协议</label>
        <select id="greenAiFormat" class="form-control" name="green_ai_format" default="<?php echo $green_ai_h('green_ai_format'); ?>">
          <option value="openai" <?php echo $green_ai['green_ai_format'] === 'openai' ? 'selected' : ''; ?>>OpenAI 兼容</option>
          <option value="anthropic" <?php echo $green_ai['green_ai_format'] === 'anthropic' ? 'selected' : ''; ?>>Anthropic Messages</option>
          <option value="gemini" <?php echo $green_ai['green_ai_format'] === 'gemini' ? 'selected' : ''; ?>>Gemini</option>
        </select>
      </div>
      <div class="green-f">
        <label for="greenAiModel">视觉模型名称</label>
        <input id="greenAiModel" class="form-control" name="green_ai_model" maxlength="200" value="<?php echo $green_ai_h('green_ai_model'); ?>" placeholder="填写支持图片输入的模型名称" autocomplete="off"/>
        <p>必须支持图片输入；这里只保存配置，不会自动调用付费模型。</p>
      </div>
      <div class="green-f">
        <label for="greenAiApi">AI 接口地址</label>
        <input id="greenAiApi" type="url" class="form-control" name="green_ai_api" value="<?php echo $green_ai_h('green_ai_api'); ?>" placeholder="https://api.example.com/v1" autocomplete="off" spellcheck="false"/>
        <p>填写服务商 API 地址；这与下方本机抽帧服务地址不同。OpenAI 兼容接口通常填到 /v1，也支持完整接口端点。</p>
      </div>
      <div class="green-f">
        <label for="greenAiKey">API Key</label>
        <input id="greenAiKey" type="password" class="form-control" name="green_ai_key" value="" maxlength="4096" autocomplete="new-password" placeholder="<?php echo !empty($green_ai['green_ai_key']) ? '已配置；留空保留原密钥' : '填写 API Key；本机免鉴权接口可留空'; ?>" aria-describedby="greenAiKeyHelp"/>
        <p id="greenAiKeyHelp">密钥不会回显。留空保留原值；本机免鉴权接口可不填。</p>
        <label class="green-ai-clear"><input type="checkbox" name="green_ai_key_clear" value="1"/> 清除已保存的 API Key</label>
      </div>
      <div class="green-f g-wide">
        <label for="greenAiPrompt">审核规则</label>
        <textarea id="greenAiPrompt" class="form-control" name="green_ai_prompt" rows="5" maxlength="8000" placeholder="已预填默认审核规则，可按需要修改"><?php echo $green_ai_h('green_ai_prompt'); ?></textarea>
        <p>默认采用参考插件的图片安全审核标准，可直接修改；清空后保存将恢复默认规则。无法判断时转人工，返回格式由系统统一处理。</p>
      </div>
    </div>
  </section>
  <section class="green-sec">
    <h3 class="green-sec-h">AI 判定与耗时<small>风险评级不是经过校准的概率，建议先观察检测记录</small></h3>
    <div class="green-grid">
      <div class="green-f">
        <label for="greenAiBlock">图片直接封禁阈值</label>
        <input id="greenAiBlock" type="number" class="form-control" name="green_ai_block" min="0" max="1" step="0.01" value="<?php echo $green_ai_h('green_ai_block'); ?>"/>
      </div>
      <div class="green-f">
        <label for="greenAiReview">图片转人工阈值</label>
        <input id="greenAiReview" type="number" class="form-control" name="green_ai_review" min="0" max="1" step="0.01" value="<?php echo $green_ai_h('green_ai_review'); ?>"/>
        <p>必须低于封禁阈值；无法判断或异常不会伪装成正常通过。</p>
      </div>
      <div class="green-f">
        <label for="greenAiTimeout">单次 AI 请求超时（秒）</label>
        <input id="greenAiTimeout" type="number" class="form-control" name="green_ai_timeout" min="5" max="120" step="1" value="<?php echo $green_ai_h('green_ai_timeout'); ?>"/>
      </div>
      <div class="green-f">
        <label for="greenAiVideoTimeout">AI 视频任务总预算（秒）</label>
        <input id="greenAiVideoTimeout" type="number" class="form-control" name="green_ai_video_timeout" min="30" max="3600" step="1" value="<?php echo $green_ai_h('green_ai_video_timeout'); ?>"/>
        <p>整个视频的多帧检测共用这段时间，与站点“待检超时时间（分钟）”不同。</p>
      </div>
      <div class="green-f">
        <label for="greenAiMaxTokens">单次回答上限（Token）</label>
        <input id="greenAiMaxTokens" type="number" class="form-control" name="green_ai_max_tokens" min="128" max="4096" step="1" value="<?php echo $green_ai_h('green_ai_max_tokens'); ?>"/>
      </div>
      <div class="green-f" data-green-ai-only style="<?php echo (string)$conf['green_check'] === '5' ? 'display:none;' : ''; ?>">
        <label for="greenAiFailopen">AI 检测失败处理</label>
        <select id="greenAiFailopen" class="form-control" name="green_ai_failopen" default="<?php echo $green_ai_h('green_ai_failopen'); ?>" <?php echo (string)$conf['green_check'] === '5' ? 'disabled' : ''; ?>>
          <option value="0" <?php echo (string)$green_ai['green_ai_failopen'] !== '1' ? 'selected' : ''; ?>>转人工审核（推荐）</option>
          <option value="1" <?php echo (string)$green_ai['green_ai_failopen'] === '1' ? 'selected' : ''; ?>>允许放行并记录失败</option>
        </select>
        <p>图片与视频共同适用。超时、缺源或接口异常默认待人工；只有明确选择允许放行才会释放。</p>
      </div>
    </div>
    <p class="green-ai-note" data-green-hybrid-only style="<?php echo (string)$conf['green_check'] !== '5' ? 'display:none;' : ''; ?>">组合检测会分别完成本机和 AI 两个阶段，本机命中也会继续检测 AI。两边都通过才放行；任一阶段封禁或转人工时采用更严格的结果，异常固定转人工，不使用单 AI 模式的失败放行设置。</p>
    <p class="green-ai-note">视频沿用下方抽帧间隔和最大帧数，每张成功抽到的画面逐一送 AI，费用和耗时随帧数增加。保存前请确认 AI 提供商允许处理这些图片。</p>
    <p class="green-ai-note">首次启用需同步更新服务器 <code>/opt/pan-nsfw/server.py</code> 和 <code>ai_client.py</code>，然后重启 <code>pan-nsfw</code>。这两个文件不包含在普通网站更新包中。</p>
  </section>
</div>
