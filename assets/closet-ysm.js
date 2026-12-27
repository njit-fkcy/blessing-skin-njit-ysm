(function () {
  var DATA_URL = '/user/closet/ysm-data';
  var SAVE_URL = '/ysm/selection';
  var REMOVE_PREFIX = '/ysm/closet/';

  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function fetchJson(url, options) {
    return fetch(url, options).then(function (resp) {
      return resp.json().catch(function () { return { ok: false }; }).then(function (data) {
        if (!resp.ok || !data.ok) throw new Error(data && data.message ? data.message : '请求失败');
        return data;
      });
    });
  }

  function render(data) {
    var container = document.querySelector('.content .container-fluid');
    if (!container) return;
    var old = document.getElementById('njit-ysm-closet');
    if (old && old.parentNode) old.parentNode.removeChild(old);

    var card = document.createElement('div');
    card.className = 'card mt-4';
    card.id = 'njit-ysm-closet';
    var html = '';
    html += '<div class="card-header d-flex justify-content-between align-items-center">';
    html += '<h3 class="card-title mb-0"><i class="fas fa-cube" aria-hidden="true"></i>&nbsp;YSM 模型</h3>';
    html += '<div><a class="btn btn-sm btn-primary mr-1" href="/models"><i class="fas fa-plus" aria-hidden="true"></i>&nbsp;去模型库添加模型</a><a class="btn btn-sm btn-default mr-1" href="https://www.njit-fkcy.top/console/guide#ysm" target="_blank" rel="noopener">服主接入教程</a><a class="btn btn-sm btn-default" href="https://www.njit-fkcy.top/console" target="_blank" rel="noopener">统一授权控制台 ↗</a></div>';
    html += '</div><div class="card-body">';
    html += '<p class="text-muted small mb-3">这里只显示已加入你衣柜的模型。勾选希望使用该模型的服务器，进入服务器后会自动授权；游戏内按 <code>Alt+Y</code> 选择模型即可。添加新模型请到 <a href="/models">模型库</a>，移出衣柜会同时取消该模型的使用授权。</p>';
    html += '<div class="alert alert-info small">服主 / 加盟服务器接入 YSM 模型库，请查看 <a href="https://www.njit-fkcy.top/console/guide#ysm" target="_blank" rel="noopener">服主接入教程</a>，并在 <a href="https://www.njit-fkcy.top/console" target="_blank" rel="noopener">统一授权控制台</a> 管理服务器节点与权限。</div>';

    var servers = data.servers || [];
    var models = data.models || [];
    var selected = data.selected || {};
    if (!models.length) {
      html += '<div class="alert alert-info mb-0">你的衣柜里还没有模型。请先到 <a href="/models">模型库</a> 浏览并点击「加入我的衣柜」。</div>';
    } else if (!servers.length) {
      html += '<div class="alert alert-info mb-0">当前没有支持 YSM 的服务器。</div>';
    } else {
      html += '<div class="row">';
      for (var i = 0; i < models.length; i++) {
        var m = models[i];
        var picked = selected[m.id] || [];
        html += '<div class="col-12 col-md-6 mb-3" data-closet-model="' + esc(m.id) + '"><div class="border rounded p-3 h-100">';
        html += '<div class="d-flex align-items-start mb-2">';
        if (m.preview_url) {
          html += '<img src="' + esc(m.preview_url) + '" alt="" style="width:84px;height:112px;object-fit:contain;border-radius:6px;background:#fff;border:1px solid #eee;margin-right:12px;flex:0 0 auto;">';
        } else {
          html += '<div class="d-flex align-items-center justify-content-center" style="width:84px;height:112px;border-radius:6px;background:#f0f0f0;margin-right:12px;flex:0 0 auto;"><i class="fas fa-cube fa-lg text-secondary"></i></div>';
        }
        html += '<div style="min-width:0;flex:1 1 auto;"><div class="font-weight-bold text-truncate">' + esc(m.name) + (m.owner ? ' <span class="badge badge-secondary">我的模型</span>' : '') + '</div>';
        html += '<div class="small text-muted text-truncate">作者：' + esc(m.author || '未填写') + '</div>';
        if (m.public) {
          html += '<div class="small mt-1"><a href="/models/' + esc(m.id) + '">查看详情</a></div>';
        }
        html += '</div></div>';
        if (m.public) {
          html += '<div class="small">';
          for (var j = 0; j < servers.length; j++) {
            var s = servers[j];
            var checked = picked.indexOf(s.id) !== -1;
            html += '<label class="d-block mb-1"><input type="checkbox" class="njit-ysm-node" data-model="' + esc(m.id) + '" data-node="' + esc(s.id) + '"' + (checked ? ' checked' : '') + '> ';
            html += esc(s.name) + ' <span class="text-muted">(' + (s.online ? '在线' : '离线') + ')</span></label>';
          }
          html += '</div>';
        } else {
          html += '<div class="small text-muted">我的模型：上传时填写的游戏 ID 已获授权，可在全部服务器使用。</div>';
        }
        html += '<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-danger njit-ysm-remove" data-model="' + esc(m.id) + '" data-name="' + esc(m.name) + '"><i class="fas fa-trash-alt" aria-hidden="true"></i>&nbsp;移出衣柜</button></div>';
        html += '</div></div>';
      }
      html += '</div>';
    }
    html += '<div id="njit-ysm-closet-tip" class="small mt-2"></div>';
    html += '</div>';
    card.innerHTML = html;
    container.appendChild(card);

    var tip = document.getElementById('njit-ysm-closet-tip');
    var boxes = card.querySelectorAll('.njit-ysm-node');
    for (var b = 0; b < boxes.length; b++) {
      boxes[b].addEventListener('change', onToggle);
    }
    var removeBtns = card.querySelectorAll('.njit-ysm-remove');
    for (var r = 0; r < removeBtns.length; r++) {
      removeBtns[r].addEventListener('click', onRemove);
    }

    function onToggle(ev) {
      var box = ev.target;
      var modelId = box.getAttribute('data-model');
      var nodes = [];
      var same = card.querySelectorAll('.njit-ysm-node[data-model="' + modelId + '"]');
      for (var x = 0; x < same.length; x++) {
        if (same[x].checked) nodes.push(same[x].getAttribute('data-node'));
      }
      var prevChecked = !box.checked;
      box.disabled = true;
      tip.textContent = '保存中…';
      fetchJson(SAVE_URL, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': csrfToken(),
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify({ model_id: modelId, nodes: nodes })
      }).then(function () {
        tip.textContent = nodes.length ? '已保存：将在所选服务器启用该模型' : '已取消选用该模型';
        box.disabled = false;
      }).catch(function (err) {
        box.checked = prevChecked;
        box.disabled = false;
        tip.textContent = '保存失败：' + (err && err.message ? err.message : '请稍后重试');
      });
    }

    function onRemove(ev) {
      var btn = ev.currentTarget;
      var modelId = btn.getAttribute('data-model');
      var name = btn.getAttribute('data-name') || modelId;
      if (!window.confirm('确定将「' + name + '」移出衣柜？移出后会同时取消你在该模型上的服务器使用授权。')) return;
      btn.disabled = true;
      tip.textContent = '正在移出…';
      fetchJson(REMOVE_PREFIX + encodeURIComponent(modelId) + '/remove', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': csrfToken(),
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify({})
      }).then(function () {
        var wrapper = card.querySelector('[data-closet-model="' + modelId + '"]');
        if (wrapper && wrapper.parentNode) wrapper.parentNode.removeChild(wrapper);
        if (!card.querySelector('[data-closet-model]')) {
          load();
        } else {
          tip.textContent = '已移出衣柜：' + name + '（已取消该模型的使用授权）';
        }
      }).catch(function (err) {
        btn.disabled = false;
        tip.textContent = '移出失败：' + (err && err.message ? err.message : '请稍后重试');
      });
    }
  }

  function load() {
    if (!document.querySelector('.content .container-fluid')) return;
    fetch(DATA_URL, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) { if (data && data.ok) render(data); })
      .catch(function () {});
  }

  function start() {
    load();
    var tries = 0;
    var timer = setInterval(function () {
      tries++;
      if (!document.getElementById('njit-ysm-closet')) load();
      if (document.getElementById('njit-ysm-closet') || tries > 20) clearInterval(timer);
    }, 500);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
