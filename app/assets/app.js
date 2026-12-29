// 青空文庫ビューアー: settings, reading position, bookmarks (localStorage)
(function () {
  'use strict';
  var SETTINGS_KEY = 'aozora-settings-v2';
  var PROGRESS_KEY = 'aozora-progress';
  var BOOKMARKS_KEY = 'aozora-bookmarks';

  function load(key, fallback) {
    try {
      var v = localStorage.getItem(key);
      return v ? JSON.parse(v) : fallback;
    } catch (e) { return fallback; }
  }
  function save(key, value) {
    try { localStorage.setItem(key, JSON.stringify(value)); } catch (e) {}
  }

  var settings = Object.assign(
    { vertical: true, fontSize: 18, lineHeight: 1.9, ruby: true, bg: 0 },
    load(SETTINGS_KEY, {})
  );
  var BGS = ['#fffdf6', '#f7f2e4', '#20242a'];

  // ---- home: continue reading ----
  var continueSection = document.getElementById('continue-section');
  if (continueSection) {
    var progress = load(PROGRESS_KEY, {});
    var items = Object.keys(progress)
      .map(function (id) { return Object.assign({ id: id }, progress[id]); })
      .filter(function (p) { return p.ratio < 0.99; })
      .sort(function (a, b) { return (b.at || 0) - (a.at || 0); })
      .slice(0, 10);
    if (items.length) {
      var list = document.getElementById('continue-list');
      items.forEach(function (p) {
        var li = document.createElement('li');
        li.className = 'work-item';
        var a = document.createElement('a');
        a.href = 'work/' + p.id;
        a.innerHTML = '<span class="work-title"></span>' +
          '<span class="work-author"></span>' +
          '<span class="progress-bar"><span class="progress-fill" style="width:' +
          Math.round(p.ratio * 100) + '%"></span></span>' +
          '<span class="work-kana">' + Math.round(p.ratio * 100) + '%</span>';
        a.querySelector('.work-title').textContent = p.title || '';
        a.querySelector('.work-author').textContent = p.author || '';
        li.appendChild(a);
        list.appendChild(li);
      });
      continueSection.hidden = false;
    }
  }

  // ---- reader ----
  var reader = document.getElementById('reader');
  if (!reader) return;
  var body = document.getElementById('reader-body');
  var workId = reader.dataset.workId;
  var title = reader.dataset.title;
  var author = reader.dataset.author;

  function applySettings() {
    reader.classList.toggle('vertical', settings.vertical);
    reader.style.setProperty('--reader-font-size', settings.fontSize + 'px');
    reader.style.setProperty('--reader-line-height', settings.lineHeight);
    reader.style.setProperty('--reader-bg', BGS[settings.bg]);
    reader.style.color = settings.bg === 2 ? '#e8e2d4' : '';
    document.body.classList.toggle('ruby-off', !settings.ruby);
    document.getElementById('btn-vertical').classList.toggle('active', settings.vertical);
    document.getElementById('btn-horizontal').classList.toggle('active', !settings.vertical);
    document.getElementById('btn-ruby').classList.toggle('active', settings.ruby);
    document.getElementById('page-prev').textContent =
      settings.vertical ? '← 次頁' : '↑ 前頁';
    document.getElementById('page-next').textContent =
      settings.vertical ? '前頁 →' : '次頁 ↓';
    document.getElementById('font-size').value = settings.fontSize;
    document.getElementById('line-height').value = settings.lineHeight;
    save(SETTINGS_KEY, settings);
  }

  function scrollRatio() {
    if (settings.vertical) {
      var max = body.scrollWidth - body.clientWidth;
      return max > 0 ? Math.abs(body.scrollLeft) / max : 0;
    }
    var maxY = body.scrollHeight - body.clientHeight;
    return maxY > 0 ? body.scrollTop / maxY : 0;
  }
  function restoreRatio(ratio) {
    if (settings.vertical) {
      var max = body.scrollWidth - body.clientWidth;
      body.scrollLeft = -max * ratio; // vertical-rl scrolls negative in most browsers
      if (Math.abs(body.scrollLeft) < 1 && ratio > 0) body.scrollLeft = max * ratio;
    } else {
      body.scrollTop = (body.scrollHeight - body.clientHeight) * ratio;
    }
  }
  var dragBar = document.getElementById('drag-bar');
  var dragFill = document.getElementById('drag-fill');
  var dragThumb = document.getElementById('drag-thumb');
  function updateProgressLabel() {
    var ratio = scrollRatio();
    document.getElementById('progress').textContent =
      Math.round(ratio * 100) + '%';
    if (!dragBar) return;
    // Vertical writing reads right to left, so the thumb starts at the
    // right end and travels left as reading progresses.
    var pos = settings.vertical ? 1 - ratio : ratio;
    dragThumb.style.left = (pos * 100) + '%';
    if (settings.vertical) {
      dragFill.style.left = (pos * 100) + '%';
      dragFill.style.width = ((1 - pos) * 100) + '%';
    } else {
      dragFill.style.left = '0';
      dragFill.style.width = (pos * 100) + '%';
    }
    dragBar.setAttribute('aria-valuenow', Math.round(ratio * 100));
  }
  if (dragBar) {
    var dragging = false;
    function dragTo(clientX) {
      var rect = dragBar.querySelector('.drag-track').getBoundingClientRect();
      var pos = (clientX - rect.left) / rect.width;
      pos = Math.min(1, Math.max(0, pos));
      restoreRatio(settings.vertical ? 1 - pos : pos);
      updateProgressLabel();
    }
    dragBar.addEventListener('pointerdown', function (ev) {
      dragging = true;
      dragBar.classList.add('dragging');
      dragBar.setPointerCapture(ev.pointerId);
      dragTo(ev.clientX);
      ev.preventDefault();
    });
    dragBar.addEventListener('pointermove', function (ev) {
      if (dragging) dragTo(ev.clientX);
    });
    function endDrag() {
      if (!dragging) return;
      dragging = false;
      dragBar.classList.remove('dragging');
      saveProgress();
    }
    dragBar.addEventListener('pointerup', endDrag);
    dragBar.addEventListener('pointercancel', endDrag);
    dragBar.addEventListener('keydown', function (ev) {
      var step = ev.key === 'ArrowRight' ? 0.05
        : ev.key === 'ArrowLeft' ? -0.05 : 0;
      if (!step) return;
      ev.preventDefault();
      ev.stopPropagation();
      // Arrow direction follows the thumb, which moves left in vertical mode.
      var ratio = scrollRatio() + (settings.vertical ? -step : step);
      restoreRatio(Math.min(1, Math.max(0, ratio)));
      updateProgressLabel();
    });
  }
  function saveProgress() {
    var progress = load(PROGRESS_KEY, {});
    progress[workId] = {
      ratio: scrollRatio(), title: title, author: author, at: Date.now()
    };
    save(PROGRESS_KEY, progress);
  }
  var saveTimer = null;
  function queueSaveProgress() {
    updateProgressLabel();
    clearTimeout(saveTimer);
    saveTimer = setTimeout(saveProgress, 300);
  }
  setInterval(saveProgress, 5000);
  window.addEventListener('pagehide', saveProgress);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') saveProgress();
  });

  function pageTurn(dir) {
    if (settings.vertical) {
      // vertical-rl: next page is to the left
      body.scrollBy({ left: -dir * body.clientWidth * 0.9, behavior: 'smooth' });
    } else {
      body.scrollBy({ top: dir * body.clientHeight * 0.9, behavior: 'smooth' });
    }
  }

  document.getElementById('btn-vertical').addEventListener('click', function () {
    var r = scrollRatio(); settings.vertical = true; applySettings(); restoreRatio(r);
  });
  document.getElementById('btn-horizontal').addEventListener('click', function () {
    var r = scrollRatio(); settings.vertical = false; applySettings(); restoreRatio(r);
  });
  document.getElementById('font-size').addEventListener('input', function (ev) {
    settings.fontSize = Number(ev.target.value); applySettings();
  });
  document.getElementById('line-height').addEventListener('input', function (ev) {
    settings.lineHeight = Number(ev.target.value); applySettings();
  });
  document.getElementById('btn-ruby').addEventListener('click', function () {
    settings.ruby = !settings.ruby; applySettings();
  });
  document.getElementById('btn-bg').addEventListener('click', function () {
    settings.bg = (settings.bg + 1) % BGS.length; applySettings();
  });
  document.getElementById('btn-bookmark').addEventListener('click', function () {
    var bookmarks = load(BOOKMARKS_KEY, {});
    bookmarks[workId] = {
      ratio: scrollRatio(), title: title, author: author, at: Date.now()
    };
    save(BOOKMARKS_KEY, bookmarks);
    this.textContent = 'しおり済み';
    var btn = this;
    setTimeout(function () { btn.textContent = 'しおり'; }, 1500);
  });
  // Left button: next page in vertical mode, previous page in horizontal.
  document.getElementById('page-prev').addEventListener('click', function () {
    pageTurn(settings.vertical ? 1 : -1);
  });
  document.getElementById('page-next').addEventListener('click', function () {
    pageTurn(settings.vertical ? -1 : 1);
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.target.tagName === 'INPUT') return;
    if (ev.key === 'ArrowDown' || ev.key === ' ' || ev.key === 'PageDown') {
      ev.preventDefault(); pageTurn(1);
    } else if (ev.key === 'ArrowUp' || ev.key === 'PageUp') {
      ev.preventDefault(); pageTurn(-1);
    } else if (settings.vertical && ev.key === 'ArrowLeft') {
      ev.preventDefault(); pageTurn(1);
    } else if (settings.vertical && ev.key === 'ArrowRight') {
      ev.preventDefault(); pageTurn(-1);
    }
  });
  body.addEventListener('scroll', queueSaveProgress, { passive: true });

  // ---- table of contents: jump to chapter headings ----
  var tocBtn = document.getElementById('btn-toc');
  var tocPanel = document.getElementById('toc-panel');
  var tocList = document.getElementById('toc-list');
  if (tocBtn && tocPanel && tocList) {
    var headings = Array.prototype.slice.call(
      body.querySelectorAll('h2, h3, h4'));
    headings = headings.filter(function (h) {
      return h.textContent.trim() !== '';
    });
    // Entries: chapter headings when the work has them. Long works without
    // headings (e.g. 旅愁) get a fallback: every 10% of the text, labelled
    // with the opening words at that point, so the panel still helps
    // finding a place instead of disappearing.
    var entries = [];
    if (headings.length >= 2) {
      headings.forEach(function (h) {
        var clone = h.cloneNode(true);
        Array.prototype.forEach.call(clone.querySelectorAll('rt'),
          function (rt) { rt.remove(); });
        var label = clone.textContent.replace(/\s+/g, ' ').trim();
        if (!label) return;
        entries.push({
          label: label,
          className: 'toc-' + h.tagName.toLowerCase(),
          go: function () {
            var bodyRect = body.getBoundingClientRect();
            var rect = h.getBoundingClientRect();
            if (settings.vertical) {
              body.scrollLeft += rect.right - bodyRect.right + 24;
            } else {
              body.scrollTop += rect.top - bodyRect.top - 12;
            }
          }
        });
      });
    } else if (body.textContent.length > 30000) {
      var bodyClone = body.cloneNode(true);
      Array.prototype.forEach.call(bodyClone.querySelectorAll('rt'),
        function (rt) { rt.remove(); });
      var fullText = bodyClone.textContent.replace(/\s+/g, '');
      for (var pct = 0; pct <= 90; pct += 10) {
        (function (pct) {
          var at = Math.floor(fullText.length * pct / 100);
          var snippet = fullText.slice(at, at + 18);
          entries.push({
            label: (pct === 0 ? '冒頭' : pct + '%') +
              (snippet ? '　' + snippet + '…' : ''),
            className: 'toc-h2',
            go: function () { restoreRatio(pct / 100); }
          });
        })(pct);
      }
    }
    if (entries.length >= 2) {
      tocBtn.hidden = false;
      entries.forEach(function (entry) {
        var item = document.createElement('button');
        item.type = 'button';
        item.className = entry.className;
        item.textContent = entry.label;
        item.title = entry.label;
        item.addEventListener('click', function () {
          tocPanel.hidden = true;
          entry.go();
          queueSaveProgress();
        });
        tocList.appendChild(item);
      });
      tocBtn.addEventListener('click', function () {
        tocPanel.hidden = !tocPanel.hidden;
      });
      document.getElementById('toc-close').addEventListener('click', function () {
        tocPanel.hidden = true;
      });
      document.addEventListener('click', function (ev) {
        if (!tocPanel.hidden && !tocPanel.contains(ev.target) &&
            ev.target !== tocBtn) {
          tocPanel.hidden = true;
        }
      });
      document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') tocPanel.hidden = true;
      });
    }
  }

  applySettings();
  var saved = load(PROGRESS_KEY, {})[workId];
  if (saved && saved.ratio > 0) {
    // restore after layout settles
    requestAnimationFrame(function () { restoreRatio(saved.ratio); updateProgressLabel(); });
  }
  updateProgressLabel();
  setTimeout(saveProgress, 1000);
})();
