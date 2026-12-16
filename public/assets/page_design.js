/**
 * 整页设计器交互层（基于 blocks.js 沉浸机制扩展）
 * section/columns 拖拽 + 组件拖入 + 属性面板 + 序列化保存
 */
(function () {
  'use strict';
  var cfg = window.__PD;
  if (!cfg) return;

  var doc = cfg.doc;
  var settings = cfg.settings;
  var surface = document.getElementById('pd-surface');
  var pdDoc = document.getElementById('pd-doc');
  var blocksInput = document.getElementById('pd-blocks-json');
  var settingsInput = document.getElementById('pd-settings-json');
  var propsPanel = document.getElementById('pd-props');
  if (!surface || !pdDoc) return;

  function newId(prefix) {
    var hex = '';
    for (var i = 0; i < 8; i++) hex += Math.floor(Math.random() * 16).toString(16);
    return prefix + '_' + hex;
  }

  /* ---------- 组件库拖入 ---------- */
  var picker = document.querySelector('.pd-picker');
  if (picker) {
    picker.querySelectorAll('.pd-add').forEach(function (btn) {
      btn.setAttribute('draggable', 'true');
      btn.addEventListener('dragstart', function (e) {
        e.dataTransfer.setData('text/plain', JSON.stringify({ kind: 'block', type: btn.dataset.add }));
        e.dataTransfer.effectAllowed = 'copy';
      });
      // 点击也加到第一个 section 的第一个 column
      btn.addEventListener('click', function () {
        addBlock(btn.dataset.add, null, null);
      });
    });
  }

  /* ---------- 拖放到 column ---------- */
  pdDoc.addEventListener('dragover', function (e) {
    var col = e.target.closest('.pd-col-blocks');
    if (!col) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'copy';
    col.classList.add('pd-drop-hl');
  });
  pdDoc.addEventListener('dragleave', function (e) {
    var col = e.target.closest('.pd-col-blocks');
    if (col) col.classList.remove('pd-drop-hl');
  });
  pdDoc.addEventListener('drop', function (e) {
    e.preventDefault();
    var col = e.target.closest('.pd-col-blocks');
    if (!col) return;
    col.classList.remove('pd-drop-hl');
    var secEl = col.closest('.pd-section');
    var colEl = col.closest('.pd-col');
    if (!secEl || !colEl) return;
    var data = e.dataTransfer.getData('text/plain');
    if (!data) return;
    var payload = JSON.parse(data);
    if (payload.kind === 'block') {
      var blk = { id: newId('blk'), type: payload.type, data: {} };
      doc.sections.forEach(function (s) { s.columns.forEach(function (c) {
        if (c.id === colEl.dataset.pdCol && c.blocks) c.blocks.push(blk);
      }); });
      rebuildCanvas();
      selectEl(colEl.querySelector('.pd-blk:last-child'));
    }
  });

  /* ---------- 加 section / column / block ---------- */
  document.querySelectorAll('[data-pd-add-section]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      doc.sections.push({ id: newId('sec'), settings: {}, columns: [{ id: newId('col'), width: 1, blocks: [] }] });
      rebuildCanvas();
    });
  });

  function addBlock(type, secId, colId) {
    var sec = null;
    if (secId) {
      doc.sections.forEach(function (s) { if (s.id === secId) sec = s; });
    }
    if (!sec) sec = doc.sections[0];
    if (!sec) return;
    var col = null;
    if (colId) {
      sec.columns.forEach(function (c) { if (c.id === colId) col = c; });
    }
    if (!col) col = sec.columns[0] || { id: newId('col'), width: 1, blocks: [] };
    if (!col.blocks) col.blocks = [];
    col.blocks.push({ id: newId('blk'), type: type, data: {} });
    rebuildCanvas();
  }

  /* ---------- 删除 section / column / block ---------- */
  pdDoc.addEventListener('click', function (e) {
    var delSec = e.target.closest('[data-pd-del-sec]');
    var delCol = e.target.closest('[data-pd-del-col]');
    var delBlk = e.target.closest('[data-pd-del-blk]');
    if (delSec) {
      var secEl = delSec.closest('.pd-section');
      var sid = secEl.dataset.pdSec;
      doc.sections = doc.sections.filter(function (s) { return s.id !== sid; });
      rebuildCanvas();
      return;
    }
    if (delCol) {
      var colEl = delCol.closest('.pd-col');
      var colId = colEl.dataset.pdCol;
      doc.sections.forEach(function (s) {
        s.columns = s.columns.filter(function (c) { return c.id !== colId; });
      });
      rebuildCanvas();
      return;
    }
    if (delBlk) {
      var blkEl = delBlk.closest('.pd-blk');
      var blkId = blkEl.dataset.pdBlk;
      doc.sections.forEach(function (s) { s.columns.forEach(function (c) {
        c.blocks = (c.blocks || []).filter(function (b) { return b.id !== blkId; });
      }); });
      rebuildCanvas();
      return;
    }
    var sec = e.target.closest('.pd-section--edit');
    var col = e.target.closest('.pd-col--edit');
    var blk = e.target.closest('.pd-blk');
    if (blk) {
      selectEl(blk);
    } else if (col) {
      selectEl(col);
    } else if (sec) {
      selectEl(sec);
    }
  });

  /* ---------- 画布重建 ---------- */
  var Blocks = window.__BLKS; // if blocks.js loaded
  function renderBlockHtml(blk) {
    if (Blocks && Blocks.renderBlock) {
      try { return Blocks.renderBlock(blk, []); } catch (e) { return ''; }
    }
    return '<div class="pd-blk-preview">' + (blk.data && blk.data.text ? blk.data.text : blk.type) + '</div>';
  }

  function rebuildCanvas() {
    var html = '';
    doc.sections.forEach(function (sec) {
      var s = sec.settings || {};
      var secStyle = '';
      if (s.bg) secStyle += 'background:' + s.bg + ';';
      if (s.padding) secStyle += 'padding:' + s.padding + ';';
      var totalW = 0;
      (sec.columns || []).forEach(function (c) { totalW += (c.width || 1); });
      if (totalW === 0) totalW = 1;
      var innerStyle = 'max-width:' + (s.max_width || 1200) + 'px;margin:0 auto;';
      if ((sec.columns || []).length > 1) innerStyle = 'display:flex;flex-wrap:wrap;' + innerStyle;

      html += '<section class="pd-section pd-section--edit" data-pd-sec="' + sec.id + '"' + (secStyle ? ' style="' + secStyle + '"' : '') + '>'
        + '<div class="pd-section-bar"><span class="pd-section-label">section</span><button type="button" data-pd-del-sec>✕</button></div>'
        + '<div class="pd-section-inner" style="' + innerStyle + '">';

      (sec.columns || []).forEach(function (col) {
        var w = Math.max(1, Math.min(4, col.width || 1));
        var pct = Math.round((w / totalW) * 100);
        var colStyle = 'width:' + pct + '%;';
        if (s.gap) colStyle += 'padding:0 ' + s.gap + 'px;';

        html += '<div class="pd-col pd-col--' + w + ' pd-col--edit" data-pd-col="' + col.id + '" style="' + colStyle + '">'
          + '<div class="pd-col-bar"><span>col·' + w + '</span><button type="button" data-pd-del-col>✕</button></div>'
          + '<div class="pd-col-blocks">';

        (col.blocks || []).forEach(function (blk) {
          var label = blk.type || '?';
          if (Blocks && Blocks.defs) {
            var defs = Blocks.defs();
            if (defs[blk.type] && defs[blk.type].label) label = defs[blk.type].label;
          }
          html += '<div class="blk-wrap pd-blk" data-pd-blk="' + blk.id + '" data-type="' + blk.type + '">'
            + '<div class="pd-blk-head"><span>' + label + '</span><button type="button" data-pd-del-blk>✕</button></div>'
            + renderBlockHtml(blk) + '</div>';
        });

        html += '</div></div>';
      });

      html += '</div></section>';
    });
    pdDoc.innerHTML = html;
    serialize();
  }

  function serialize() {
    blocksInput.value = JSON.stringify(doc);
    settingsInput.value = JSON.stringify(settings);
  }

  /* ---------- 属性面板 ---------- */
  function selectEl(el) {
    if (!el) return;
    if (el.classList.contains('pd-blk')) {
      renderBlockProps(el.dataset.pdBlk);
    } else if (el.classList.contains('pd-col')) {
      renderColProps(el.dataset.pdCol);
    } else if (el.classList.contains('pd-section')) {
      renderSecProps(el.dataset.pdSec);
    }
  }

  function findBlock(blkId) {
    var sec, col;
    doc.sections.forEach(function (s) { s.columns.forEach(function (c) {
      (c.blocks || []).forEach(function (b) { if (b.id === blkId) { sec = s; col = c; } });
    }); });
    if (!col) return null;
    return { sec: sec, col: col, blk: col.blocks.find(function (b) { return b.id === blkId; }) };
  }

  function renderBlockProps(blkId) {
    var found = findBlock(blkId);
    if (!found) return;
    var b = found.blk;
    var h = '<div class="pd-props-title">' + b.type + '</div>';
    h += '<div class="pd-props-field"><label>text</label><input type="text" data-pd-prop="data.text" value="' + (b.data.text || '') + '"></div>';
    h += '<div class="pd-props-field"><label>align</label><select data-pd-prop="style.align"><option value="left">left</option><option value="center">center</option><option value="right">right</option></select></div>';
    propsPanel.innerHTML = h;
    propsPanel.querySelectorAll('[data-pd-prop]').forEach(function (inp) {
      inp.addEventListener('change', function () {
        var path = inp.dataset.pdProp.split('.');
        if (path[0] === 'data') b.data[path[1]] = inp.value;
        if (path[0] === 'style') { if (!b.style) b.style = {}; b.style[path[1]] = inp.value; }
        serialize();
        rebuildCanvas();
      });
    });
  }

  function renderColProps(colId) {
    doc.sections.forEach(function (s) { s.columns.forEach(function (c) {
      if (c.id === colId) {
        propsPanel.innerHTML = '<div class="pd-props-title">column</div>'
          + '<div class="pd-props-field"><label>width (1-4)</label><input type="number" min="1" max="4" value="' + (c.width || 1) + '" data-pd-colw></div>';
        var inp = propsPanel.querySelector('[data-pd-colw]');
        inp.addEventListener('change', function () { c.width = Math.max(1, Math.min(4, parseInt(inp.value) || 1)); serialize(); rebuildCanvas(); });
      }
    }); });
  }

  function renderSecProps(secId) {
    doc.sections.forEach(function (s) {
      if (s.id === secId) {
        var st = s.settings || {};
        propsPanel.innerHTML = '<div class="pd-props-title">section</div>'
          + '<div class="pd-props-field"><label>bg</label><input type="color" value="' + (st.bg || '#ffffff') + '" data-pd-sec="bg"></div>'
          + '<div class="pd-props-field"><label>padding</label><input type="text" value="' + (st.padding || '') + '" data-pd-sec="padding"></div>'
          + '<div class="pd-props-field"><label>max-width</label><input type="number" value="' + (st.max_width || 1200) + '" data-pd-sec="max_width"></div>'
          + '<div class="pd-props-field"><label>noindex</label><input type="checkbox"' + (settings.noindex ? ' checked' : '') + ' data-pd-set="noindex"></div>';
        propsPanel.querySelectorAll('[data-pd-sec]').forEach(function (inp) {
          inp.addEventListener('change', function () {
            st[inp.dataset.pdSec] = inp.type === 'number' ? parseInt(inp.value) : inp.value;
            serialize(); rebuildCanvas();
          });
        });
        var ni = propsPanel.querySelector('[data-pd-set="noindex"]');
        if (ni) ni.addEventListener('change', function () { settings.noindex = ni.checked; serialize(); });
      }
    });
  }

  /* ---------- 序列化到 hidden inputs（保存时） ---------- */
  var saveForm = document.getElementById('pd-save-form');
  if (saveForm) {
    saveForm.addEventListener('submit', function () {
      serialize();
    });
  }

  // 初始序列化
  serialize();
})();
