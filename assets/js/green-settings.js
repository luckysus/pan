(function () {
  'use strict';
  if (window.PanGreenSettings) { window.PanGreenSettings.scan(); return; }
  function scan() {
    document.querySelectorAll('select[name="green_check"]').forEach(function (engine) {
      var form = engine.closest('form');
      if (!form || form.hasAttribute('data-green-settings-bound')) return;
      form.setAttribute('data-green-settings-bound', '');
      var health = null, fetched = false;
      ['green_check', 'green_video', 'green_check_porn', 'green_check_terrorism'].forEach(function (name) {
        var select = form.querySelector('select[name="' + name + '"]');
        if (select && select.hasAttribute('default')) select.value = select.getAttribute('default') || '0';
      });
      function group(selector, visible) {
        form.querySelectorAll(selector).forEach(function (node) {
          node.style.display = visible ? '' : 'none';
          node.querySelectorAll('input,select,textarea').forEach(function (field) { field.disabled = !visible; });
        });
      }
      function status() {
        var output = form.querySelector('#greenhealth'); if (!output) return;
        var mode = engine.value, text = '', bad = false;
        if (mode !== '3' && mode !== '4' && mode !== '5') text = mode === '0' ? '内容检测已关闭。' : '当前使用云接口，无需本机模型服务。';
        else if (!health) text = fetched ? '检测服务状态查不到，请检查服务地址与访问令牌。' : '检测服务状态查询中…';
        else if (health.code !== 0) { text = '检测服务连不上：' + String(health.msg || '请检查服务地址与访问令牌。'); bad = true; }
        else {
          var queue = Math.max(0, Number(health.queue) || 0);
          if (mode === '4' || mode === '5') {
            if (mode === '5' && !health.hybrid_supported) { text = '当前检测服务不支持本机 + AI 双重检测，请更新 server.py、ai_client.py 并重启 pan-nsfw。'; bad = true; }
            else if (!health.ai_supported) { text = '当前检测服务不支持 AI，请更新 server.py、ai_client.py 并重启 pan-nsfw。'; bad = true; }
            else if (mode === '5' && !(Number(health.models) > 0)) { text = '组合检测需要至少一个本机模型，当前未加载成功。请检查检测服务的模型配置和依赖，重启后再试。AI 提供商接口尚未真实验证。'; bad = true; }
            else {
              var model = form.querySelector('[name="green_ai_model"]'), api = form.querySelector('[name="green_ai_api"]');
              var name = model && model.value.trim() || String(health.ai_model || '未填写');
              text = mode === '5' ? '检测服务支持双重检测，已加载 ' + Math.max(0, Number(health.models) || 0) + ' 个本机模型；AI 模型：' + name : '检测服务支持 AI，模型：' + name;
              text += '；提供商接口尚未真实验证；队列 ' + queue;
              if (!api || !api.value.trim() || !model || !model.value.trim()) { text += '。请先填写并保存 AI 接口与视觉模型。'; bad = true; }
            }
          } else text = '已加载 ' + Math.max(0, Number(health.models) || 0) + ' 个模型，队列 ' + queue;
          if (!bad) {
            if (health.video) text += '；视频抽帧可用（ffmpeg ' + String(health.ffmpeg || '可用') + '）。';
            else { text += '；视频抽帧不可用：检测服务没有可用的 ffmpeg。'; bad = true; }
          }
        }
        output.textContent = text;
        output.classList.toggle('text-danger', bad);
        output.setAttribute('role', 'status'); output.setAttribute('aria-live', 'polite');
      }
      function update() {
        var hybrid = engine.value === '5';
        var local = engine.value === '3' || engine.value === '4' || hybrid;
        group('#green_aliyun', engine.value === '1');
        group('#green_qcloud', engine.value === '2');
        group('#green_local', local);
        group('#green_self', engine.value === '3' || hybrid);
        group('[data-green-model-only]', engine.value === '3' || hybrid);
        group('#green_ai', engine.value === '4' || hybrid);
        group('[data-green-ai-only]', engine.value === '4');
        group('[data-green-hybrid-only]', hybrid);
        var video = form.querySelector('[name="green_video"]');
        group('#green_video_', local && video && video.value === '1');
        var porn = form.querySelector('[name="green_check_porn"]'), terrorism = form.querySelector('[name="green_check_terrorism"]');
        group('#green_check_porn_', engine.value === '1' && porn && porn.value === '1');
        group('#green_check_terrorism_', engine.value === '1' && terrorism && terrorism.value === '1');
        status();
      }
      form.addEventListener('change', update);
      form.addEventListener('input', function (event) { if (event.target.name === 'green_ai_api' || event.target.name === 'green_ai_model') status(); });
      update();
      if (window.jQuery) window.jQuery.getJSON('./ajax.php?act=greenhealth', function (result) {
        if (!form.isConnected) return; health = result; fetched = true; status();
      }).fail(function () { if (!form.isConnected) return; fetched = true; status(); });
    });
  }
  window.PanGreenSettings = {scan: scan};
  scan();
})();
