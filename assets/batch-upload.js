(function () {
  var FORM_ID = 'njit-ysm-batch-form';
  var UPLOAD_URL = '/user/ysm/upload';
  var MAX_FILES = 50;
  var MAX_BYTES = 100 * 1024 * 1024;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function humanSize(bytes) {
    if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
    if (bytes >= 1024) return Math.round(bytes / 1024) + ' KB';
    return bytes + ' B';
  }

  function init() {
    var form = document.getElementById(FORM_ID);
    if (!form) return;
    var input = document.getElementById('njit-ysm-batch-files');
    var submit = document.getElementById('njit-ysm-batch-submit');
    var summary = document.getElementById('njit-ysm-batch-summary');
    var progress = document.getElementById('njit-ysm-batch-progress');
    var playersInput = document.getElementById('njit-ysm-batch-players');
    var visibilityInput = document.getElementById('njit-ysm-batch-visibility');
    var tokenInput = form.querySelector('input[name="_token"]');
    if (!input || !submit || !progress) return;

    function token() {
      if (tokenInput && tokenInput.value) return tokenInput.value;
      var meta = document.querySelector('meta[name="csrf-token"]');
      return meta ? meta.getAttribute('content') : '';
    }

    function renderTable(files) {
      var rows = '';
      for (var i = 0; i < files.length; i++) {
        rows += '<tr data-batch-row="' + i + '">';
        rows += '<td class="text-break">' + esc(files[i].name) + '</td>';
        rows += '<td class="text-nowrap">' + esc(humanSize(files[i].size || 0)) + '</td>';
        rows += '<td class="njit-batch-status text-muted">等待上传</td>';
        rows += '</tr>';
      }
      progress.innerHTML = '<div class="table-responsive"><table class="table table-sm table-bordered mb-0"><thead><tr><th>文件</th><th>大小</th><th style="width:48%;">状态</th></tr></thead><tbody>' + rows + '</tbody></table></div>';
    }

    function setStatus(index, html, cls) {
      var tr = progress.querySelector('tr[data-batch-row="' + index + '"]');
      if (!tr) return;
      var cell = tr.querySelector('.njit-batch-status');
      if (!cell) return;
      cell.className = 'njit-batch-status ' + (cls || '');
      cell.innerHTML = html;
    }

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (submit.disabled) return;
      var files = Array.prototype.slice.call(input.files || []);
      if (!files.length) {
        window.alert('请先选择要批量上传的模型文件（可多选）');
        return;
      }
      if (files.length > MAX_FILES) {
        window.alert('单次最多批量上传 ' + MAX_FILES + ' 个文件，请分多批上传');
        return;
      }
      var players = playersInput ? playersInput.value : '';
      var visibility = visibilityInput ? visibilityInput.value : 'private';
      var csrf = token();
      var index = 0;
      var okCount = 0;
      var failCount = 0;

      submit.disabled = true;
      input.disabled = true;
      renderTable(files);
      summary.textContent = '共 ' + files.length + ' 个文件，准备上传…';

      function finish() {
        submit.disabled = false;
        input.disabled = false;
        input.value = '';
        var html = '完成：成功 ' + okCount + ' 个，失败 ' + failCount + ' 个';
        if (okCount > 0) {
          html += ' · <a href="/user/closet">前往我的衣柜</a> · <a href="/user/ysm">刷新我的模型列表</a>';
        }
        summary.innerHTML = html;
      }

      function step() {
        if (index >= files.length) {
          finish();
          return;
        }
        var i = index++;
        var file = files[i];
        var fileName = file.name || ('文件 ' + (i + 1));
        var ext = fileName.indexOf('.') !== -1 ? fileName.split('.').pop().toLowerCase() : '';
        summary.textContent = '正在上传第 ' + (i + 1) + ' / ' + files.length + ' 个：' + fileName + '（渲染预览与审核可能需要数秒到数十秒）';

        if (['zip', 'ysm'].indexOf(ext) === -1) {
          failCount++;
          setStatus(i, '失败：仅支持 zip 或 ysm 格式', 'text-danger');
          step();
          return;
        }
        if (!file.size) {
          failCount++;
          setStatus(i, '失败：文件为空', 'text-danger');
          step();
          return;
        }
        if (file.size > MAX_BYTES) {
          failCount++;
          setStatus(i, '失败：模型文件大小需在 100MB 以内', 'text-danger');
          step();
          return;
        }

        setStatus(i, '上传中（自动渲染 3D 预览并进行 AI 审核）…', 'text-info');
        var fd = new FormData();
        fd.append('model', file, file.name);
        fd.append('auto_name', '1');
        fd.append('players', players);
        fd.append('visibility', visibility);
        fd.append('_token', csrf);

        fetch(UPLOAD_URL, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrf,
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: fd
        }).then(function (resp) {
          return resp.json().catch(function () {
            return { ok: false, message: '服务器响应异常（HTTP ' + resp.status + '）' };
          }).then(function (data) {
            return { resp: resp, data: data || {} };
          });
        }).then(function (result) {
          var data = result.data || {};
          if (result.resp.ok && data.ok) {
            okCount++;
            var msg = '成功';
            if (data.name) msg += '：' + esc(data.name);
            if (data.model_id) msg += '（<code>' + esc(data.model_id) + '</code>）';
            if (data.previews) msg += ' · ' + Number(data.previews) + ' 张预览';
            msg += ' · 已加入衣柜';
            setStatus(i, msg, 'text-success');
          } else {
            failCount++;
            setStatus(i, '失败：' + esc(data.message || ('HTTP ' + result.resp.status)), 'text-danger');
          }
        }).catch(function (err) {
          failCount++;
          setStatus(i, '失败：网络错误 ' + esc(err && err.message ? err.message : '请重试'), 'text-danger');
        }).then(function () {
          step();
        });
      }

      step();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
