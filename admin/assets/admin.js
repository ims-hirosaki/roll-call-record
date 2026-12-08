/* =====================================================
   点呼記録システム - 管理画面 JS
   画面ごとの初期化は tenrecData.page（daily / list / inspect / master）で切り替える。
   サーバーとの通信はすべて admin-ajax.php（tenrec_* アクション）。
   ===================================================== */
(function () {
  'use strict';

  const D = window.tenrecData || {};
  const CAN_EDIT = !!D.canEdit;

  // ============================================================
  // 共通ユーティリティ
  // ============================================================

  /** HTML エスケープ（innerHTML に値を埋め込むときは必ず通す） */
  function esc(v) {
    return String(v === null || v === undefined ? '' : v)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /**
   * admin-ajax 呼び出し。成功時は data を返し、失敗時は Error を投げる（err.code にエラーコード）。
   * オブジェクト・配列の値は JSON 文字列にして送る。
   */
  async function ajax(action, params) {
    const fd = new FormData();
    fd.append('action', action);
    fd.append('nonce', D.nonce || '');
    Object.entries(params || {}).forEach(([k, v]) => {
      if (v === null || v === undefined) v = '';
      fd.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
    });

    const res = await fetch(D.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
    let json;
    try {
      json = await res.json();
    } catch (e) {
      throw new Error('通信エラー（' + res.status + '）');
    }
    if (!json || json.success !== true) {
      const data = (json && json.data) || {};
      const err = new Error(data.message || (json === -1 ? 'セッションの有効期限が切れました。ページを再読み込みしてください。' : '処理に失敗しました。'));
      err.code = data.code || '';
      throw err;
    }
    return json.data;
  }

  /** 画面全体のローディング表示 */
  function showLoading(show) {
    let el = document.getElementById('tenrec-loading');
    if (!el) {
      el = document.createElement('div');
      el.id = 'tenrec-loading';
      el.textContent = '⏳ 読み込み中...';
      document.body.appendChild(el);
    }
    el.style.display = show ? 'flex' : 'none';
  }

  /** CSV をダウンロードさせる（UTF-8 BOM 付き） */
  function downloadCSV(text, filename) {
    const blob = new Blob(['﻿' + text], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    a.click();
  }

  /** ページ見出し右側の今日の日付 */
  function updateToday() {
    const el = document.getElementById('tenrec-today');
    if (!el) return;
    el.textContent = new Date().toLocaleDateString('ja-JP', { year: 'numeric', month: 'long', day: 'numeric', weekday: 'short' });
  }

  // ── 日付 ──
  const WEEKDAY_JA = ['日', '月', '火', '水', '木', '金', '土'];
  const WAREKI = {
    2019: '令和1', 2020: '令和2', 2021: '令和3', 2022: '令和4', 2023: '令和5',
    2024: '令和6', 2025: '令和7', 2026: '令和8', 2027: '令和9', 2028: '令和10'
  };

  function dateToYMD(d) {
    return d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0');
  }
  function ymdToDate(s) {
    return new Date(s.slice(0, 4), s.slice(4, 6) - 1, s.slice(6, 8));
  }
  function warekiYear(y) {
    return WAREKI[y] ? WAREKI[y] + '年' : y + '年';
  }
  function formatDateJa(s) {
    const d = ymdToDate(s);
    return `${warekiYear(d.getFullYear())}${d.getMonth() + 1}月${d.getDate()}日（${WEEKDAY_JA[d.getDay()]}）`;
  }
  function getDaysInMonth(year, month) {
    return new Date(year, month, 0).getDate();
  }
  function thisMonthValue() {
    const now = new Date();
    return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0');
  }

  // ============================================================
  // データ（画面内で保持）
  // ============================================================
  let dailyData = {};          // { YYYYMMDD: { supervisor, manager, manager2, helper, helper2, entries:[...] } }
  const loadedMonths = new Set();
  let execMaster = [];
  let vehicleMaster = [];
  let vehicleTypes = [];

  /** 指定月（YYYYMM）の日次記録を取得して dailyData にマージ */
  async function loadMonthData(ymStr) {
    const y = Number(ymStr.slice(0, 4)), m = Number(ymStr.slice(4, 6));
    const from = ymStr + '01';
    const to = ymStr + String(getDaysInMonth(y, m)).padStart(2, '0');
    try {
      const data = await ajax('tenrec_daily_get_range', { from, to });
      Object.assign(dailyData, data || {});
      loadedMonths.add(ymStr);
    } catch (e) {
      console.error('月次データ読み込みエラー:', e);
    }
  }

  /** 未取得の月なら取得する */
  async function ensureMonthLoaded(ymStr) {
    if (loadedMonths.has(ymStr)) return;
    showLoading(true);
    await loadMonthData(ymStr);
    showLoading(false);
  }

  /** 1日分を保存 */
  async function saveDailyData(ymd) {
    if (!CAN_EDIT || !ymd) return;
    const day = dailyData[ymd];
    if (!day) return;
    try {
      await ajax('tenrec_daily_save', {
        ymd,
        supervisor: day.supervisor, manager: day.manager, manager2: day.manager2,
        helper: day.helper, helper2: day.helper2,
        entries: day.entries
      });
    } catch (e) {
      console.error('保存エラー:', e);
    }
  }

  // ── マスタからの選択肢 ──
  function carLabel(v) {
    return [v.bureau, v.classNo, v.usage, v.num].filter(Boolean).join(' ');
  }
  function optionsHTML(values, selected) {
    return ['', ...values].map(v =>
      `<option value="${esc(v)}" ${v === selected ? 'selected' : ''}>${v ? esc(v) : '— 選択 —'}</option>`
    ).join('');
  }
  function carOptions(selected) {
    return optionsHTML(vehicleMaster.map(carLabel).filter(Boolean), selected);
  }
  function driverOptions(selected) {
    return optionsHTML([...new Set(vehicleMaster.map(v => v.driver).filter(Boolean))], selected);
  }
  function execOptions(selected) {
    return optionsHTML(execMaster.map(e => e.name).filter(Boolean), selected);
  }

  // ============================================================
  // 日毎点呼記録
  // ============================================================
  const PFXS = ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7'];

  /** 7回分の点呼の見出し定義（画面・印刷共通） */
  const GROUPS = [
    { label: '乗　務　前　点　呼', bg: 'blue', k: '①②③④', border: 'border-left:2px solid #93c5fd;' },
    { label: '乗　務　途　中　点　呼', bg: 'green', k: '①②④', border: 'border-left:2px solid #86efac;' },
    { label: '乗　務　後　点　呼', bg: 'red', k: '①⑤⑥⑦', border: 'border-left:2px solid #fca5a5;' },
    { label: '乗　務　前　点　呼', bg: 'blue', k: '①②③④', border: 'border-left:3px solid #94a3b8;' },
    { label: '乗　務　後　点　呼', bg: 'red', k: '①⑤⑥⑦', border: '' },
    { label: '乗　務　前　点　呼', bg: 'blue', k: '①②③④', border: 'border-left:3px solid #94a3b8;' },
    { label: '乗　務　後　点　呼', bg: 'red', k: '①⑤⑥⑦', border: '' },
  ];
  const GROUP_COLORS = {
    blue: { head: '#1d4ed8', light: '#dbeafe', text: '#1e3a8a' },
    green: { head: '#15803d', light: '#dcfce7', text: '#14532d' },
    red: { head: '#b91c1c', light: '#fee2e2', text: '#7f1d1d' },
  };

  /** 新しい運行記録 1 行 */
  function emptyEntry() {
    const e = { car: '', driver: '', dest: '' };
    PFXS.forEach(p => {
      e[p + 'Method'] = ''; e[p + 'Alco'] = '有'; e[p + 'AlcoVal'] = '0';
      e[p + 'Kakunin'] = ''; e[p + 'Time'] = ''; e[p + 'Exec'] = '';
    });
    e.note = '';
    return e;
  }

  const METHOD_TO_KAKUNIN = {};
  const TIME_TO_EXEC = {};
  PFXS.forEach(p => {
    METHOD_TO_KAKUNIN[p + 'Method'] = p + 'Kakunin';
    TIME_TO_EXEC[p + 'Time'] = p + 'Exec';
  });

  let currentDate = dateToYMD(new Date());

  function getOrCreateDay(ymd) {
    if (!dailyData[ymd]) {
      dailyData[ymd] = { supervisor: '', manager: '', manager2: '', helper: '', helper2: '', entries: [] };
    }
    // 旧データ互換
    const d = dailyData[ymd];
    if (d.supervisor === undefined) d.supervisor = '';
    if (d.manager2 === undefined) d.manager2 = '';
    if (d.helper2 === undefined) d.helper2 = '';
    if (!Array.isArray(d.entries)) d.entries = [];
    return d;
  }

  function entryTheadHTML() {
    const subTh = (g, i, html) => {
      const c = GROUP_COLORS[g.bg];
      return `<th style="background:${c.light};font-size:10px;color:${c.text};font-weight:700;${i === 0 ? g.border : ''}">${html}</th>`;
    };
    let r1 = '', r2 = '', r3 = '';
    GROUPS.forEach(g => {
      const c = GROUP_COLORS[g.bg];
      r1 += `<th colspan="6" style="background:${c.head};text-align:center;color:#ffffff;font-weight:700;${g.border}">${g.label}</th>`;
      r2 += subTh(g, 0, '点呼方法')
        + `<th colspan="2" style="background:${c.light};font-size:10px;color:${c.text};font-weight:700;">アルコール検知器</th>`
        + subTh(g, 1, `確認事項<br>${g.k}`) + subTh(g, 1, '点呼時間') + subTh(g, 1, '点呼<br>執行者');
      r3 += subTh(g, 0, '') + subTh(g, 1, '使用有無') + subTh(g, 1, '測定結果') + subTh(g, 1, '') + subTh(g, 1, '') + subTh(g, 1, '');
    });
    return `<thead>
      <tr>
        <th rowspan="3">#</th>
        <th rowspan="3">登録車番<br>（車番）</th>
        <th rowspan="3">運転者名</th>
        <th rowspan="3">作業割当<br>（行き先）</th>
        ${r1}
        <th rowspan="3">指示事項<br>報告事項<br>その他必要事項</th>
        ${CAN_EDIT ? '<th rowspan="3"></th>' : ''}
      </tr>
      <tr>${r2}</tr>
      <tr>${r3}</tr>
    </thead>`;
  }

  function renderDailyView(ymd) {
    currentDate = ymd;
    const day = getOrCreateDay(ymd);
    const cont = document.getElementById('daily-content');

    const editButtons = CAN_EDIT ? `
      <div class="date-header-actions">
        <button type="button" class="btn btn-secondary btn-sm" id="btn-copy-prev">📋 前日コピー</button>
        <button type="button" class="btn btn-secondary btn-sm" id="btn-auto-exec" title="未入力の執行者欄をマスタの曜日・時間帯から自動補完">⚡ 執行者自動補完</button>
        <button type="button" class="btn btn-danger btn-sm" id="btn-clear-day">🗑 クリア</button>
      </div>` : '';

    cont.innerHTML = `
    <div class="date-header">
      <div>
        <div class="date-label">${ymd.slice(0, 4)}-${ymd.slice(4, 6)}-${ymd.slice(6, 8)}</div>
        <div class="date-sub">${formatDateJa(ymd)}</div>
      </div>
      ${editButtons}
    </div>

    <div class="daily-section">
      <div class="card-title section-title">👥 点呼執行者</div>
      <div class="form-row">
        <div class="form-group"><label>統括管理者</label><div id="supervisor-select-wrap"></div></div>
        <div class="form-group"><label>運行管理者</label><div id="mgr-select-wrap"></div></div>
        <div class="form-group"><label>運行管理者</label><div id="mgr2-select-wrap"></div></div>
        <div class="form-group"><label>補助者</label><div id="hlp-select-wrap"></div></div>
        <div class="form-group"><label>補助者</label><div id="hlp2-select-wrap"></div></div>
      </div>
    </div>

    <div class="daily-section">
      <div class="card-title section-title">🚛 運行記録一覧</div>
      <div class="tbl-wrap">
        <table id="entry-table">${entryTheadHTML()}<tbody id="entry-tbody"></tbody></table>
      </div>
      ${CAN_EDIT ? '<button type="button" class="add-row-btn" id="add-row-btn">＋ 行を追加</button>' : ''}
    </div>`;

    if (CAN_EDIT) {
      cont.querySelector('#btn-copy-prev').addEventListener('click', () => copyFromYesterday(currentDate));
      cont.querySelector('#btn-auto-exec').addEventListener('click', () => autoFillExecs(currentDate));
      cont.querySelector('#btn-clear-day').addEventListener('click', () => clearDay(currentDate));
      cont.querySelector('#add-row-btn').addEventListener('click', () => addEntry(currentDate));
    }

    cont.querySelector('#supervisor-select-wrap').appendChild(makeManagerSelEl(day.supervisor, 'supervisor'));
    cont.querySelector('#mgr-select-wrap').appendChild(makeManagerSelEl(day.manager, 'manager'));
    cont.querySelector('#mgr2-select-wrap').appendChild(makeManagerSelEl(day.manager2, 'manager2'));
    cont.querySelector('#hlp-select-wrap').appendChild(makeManagerSelEl(day.helper, 'helper'));
    cont.querySelector('#hlp2-select-wrap').appendChild(makeManagerSelEl(day.helper2, 'helper2'));

    const tbody = cont.querySelector('#entry-tbody');
    day.entries.forEach((e, i) => tbody.appendChild(buildEntryTr(ymd, i, e)));

    // 既存行が10行未満の場合、表示上の空行を補完（この時点では保存しない）
    if (CAN_EDIT) {
      const INITIAL_ROWS = 10;
      for (let i = day.entries.length; i < INITIAL_ROWS; i++) {
        day.entries.push(emptyEntry());
        tbody.appendChild(buildEntryTr(ymd, i, day.entries[i]));
      }
    }
  }

  // ── 行の部品 ──
  function lockIfViewer(el) {
    if (!CAN_EDIT) el.disabled = true;
    return el;
  }

  function makeManagerSelEl(selected, field) {
    const s = document.createElement('select');
    s.className = 'tenrec-sel tenrec-sel-manager';
    ['', ...execMaster.map(e => e.name).filter(Boolean)].forEach(name => {
      const o = document.createElement('option');
      o.value = name; o.textContent = name || '— 選択 —';
      if (name === selected) o.selected = true;
      s.appendChild(o);
    });
    s.addEventListener('change', function () { updateManager(currentDate, field, this.value); });
    return lockIfViewer(s);
  }

  function makeTd(child) {
    const td = document.createElement('td');
    if (child) td.appendChild(child);
    return td;
  }

  function onEntryChange(field) {
    return function () {
      const idx = parseInt(this.closest('tr').dataset.idx, 10);
      updateEntry(currentDate, idx, field, this.value);
    };
  }

  function makeSelectEl(html, widthClass, field, dataField) {
    const s = document.createElement('select');
    s.className = 'tenrec-sel tenrec-sel-entry ' + widthClass;
    s.innerHTML = html;
    if (dataField) s.dataset.field = dataField;
    s.addEventListener('change', onEntryChange(field));
    return lockIfViewer(s);
  }

  function makeChoiceSelEl(choices, val, className, field) {
    const s = document.createElement('select');
    s.className = className;
    choices.forEach(([v, t]) => {
      const o = document.createElement('option');
      o.value = v; o.textContent = t;
      if (v === val) o.selected = true;
      s.appendChild(o);
    });
    s.addEventListener('change', onEntryChange(field));
    return lockIfViewer(s);
  }

  function makeMethodSelEl(val, field) {
    return makeChoiceSelEl([['', '—'], ['電話', '電話'], ['対面', '対面']], val, 'tenrec-sel tenrec-sel-method', field);
  }

  function makeAlcoSelEl(val, field) {
    return makeChoiceSelEl([['有', '有'], ['無', '無']], val, 'tenrec-sel tenrec-sel-alco', field);
  }

  function makeTextInputEl(val, width, field) {
    const inp = document.createElement('input');
    inp.type = 'text';
    inp.className = 'tenrec-inp';
    inp.value = val || '';
    inp.style.width = width;
    inp.addEventListener('change', onEntryChange(field));
    return lockIfViewer(inp);
  }

  function makeTimeInputEl(val, field) {
    const inp = document.createElement('input');
    inp.type = 'time';
    inp.className = 'tenrec-inp tenrec-inp-time';
    inp.value = val || '';
    inp.addEventListener('change', onEntryChange(field));
    return lockIfViewer(inp);
  }

  /** 確認事項（点呼方法が入っていれば〇） */
  function makeKakuninCell(method, field) {
    const span = document.createElement('span');
    span.className = 'kakunin-cell';
    span.dataset.field = field;
    span.textContent = method ? '〇' : '';
    return span;
  }

  function buildEntryTr(ymd, i, e) {
    const tr = document.createElement('tr');
    tr.dataset.idx = i;

    const numTd = document.createElement('td');
    numTd.className = 'td-mono td-center';
    numTd.textContent = i + 1;
    tr.appendChild(numTd);

    tr.appendChild(makeTd(makeSelectEl(carOptions(e.car || ''), 'w110', 'car')));
    tr.appendChild(makeTd(makeSelectEl(driverOptions(e.driver || ''), 'w90', 'driver', 'driver')));
    tr.appendChild(makeTd(makeTextInputEl(e.dest, '80px', 'dest')));

    PFXS.forEach(p => {
      tr.appendChild(makeTd(makeMethodSelEl(e[p + 'Method'] || '', p + 'Method')));
      tr.appendChild(makeTd(makeAlcoSelEl(e[p + 'Alco'] || '有', p + 'Alco')));
      tr.appendChild(makeTd(makeTextInputEl(e[p + 'AlcoVal'] || '0', '36px', p + 'AlcoVal')));
      tr.appendChild(makeTd(makeKakuninCell(e[p + 'Method'] || '', p + 'Kakunin')));
      tr.appendChild(makeTd(makeTimeInputEl(e[p + 'Time'], p + 'Time')));
      tr.appendChild(makeTd(makeSelectEl(execOptions(e[p + 'Exec'] || ''), 'w90', p + 'Exec', p + 'Exec')));
    });

    tr.appendChild(makeTd(makeTextInputEl(e.note, '100px', 'note')));

    if (CAN_EDIT) {
      const delBtn = document.createElement('button');
      delBtn.type = 'button';
      delBtn.className = 'btn btn-danger btn-sm';
      delBtn.textContent = '✕';
      delBtn.addEventListener('click', function () { removeEntry(this.closest('tr')); });
      tr.appendChild(makeTd(delBtn));
    }
    return tr;
  }

  /** 行内の select に値をセット（選択肢になければ追加） */
  function setRowSelect(i, field, val) {
    const tbody = document.getElementById('entry-tbody');
    if (!tbody) return;
    const tr = tbody.querySelector('tr[data-idx="' + i + '"]');
    if (!tr) return;
    const s = tr.querySelector('select[data-field="' + field + '"]');
    if (!s) return;
    if (![...s.options].some(o => o.value === val)) {
      const opt = document.createElement('option');
      opt.value = val; opt.textContent = val;
      s.appendChild(opt);
    }
    s.value = val;
  }

  async function updateEntry(ymd, i, field, val) {
    if (!CAN_EDIT) return;
    const day = getOrCreateDay(ymd);
    if (i < 0 || i >= day.entries.length) return;
    const entry = day.entries[i];
    entry[field] = val;

    // 確認事項の連動：点呼方法が選択されたら〇をセット（印刷にも使う）
    if (METHOD_TO_KAKUNIN[field]) {
      const kf = METHOD_TO_KAKUNIN[field];
      entry[kf] = val ? '〇' : '';
      const tr = document.querySelector('#entry-tbody tr[data-idx="' + i + '"]');
      const span = tr && tr.querySelector('span[data-field="' + kf + '"]');
      if (span) span.textContent = entry[kf];
    }

    // 車番 → 運転者を自動セット（運転者が空のときだけ）
    if (field === 'car') {
      const matched = vehicleMaster.find(v => carLabel(v) === val);
      if (matched && matched.driver && !entry.driver) {
        entry.driver = matched.driver;
        setRowSelect(i, 'driver', matched.driver);
      }
    }

    // 点呼時間 → 執行者を自動補完（執行者が空のときだけ）
    if (TIME_TO_EXEC[field] && !entry[TIME_TO_EXEC[field]]) {
      const exec = resolveExec(ymd, val);
      if (exec) {
        entry[TIME_TO_EXEC[field]] = exec;
        setRowSelect(i, TIME_TO_EXEC[field], exec);
      }
    }

    await saveDailyData(ymd);
  }

  async function updateManager(ymd, field, val) {
    if (!CAN_EDIT) return;
    getOrCreateDay(ymd)[field] = val;
    await saveDailyData(ymd);
  }

  async function addEntry(ymd) {
    const day = getOrCreateDay(ymd);
    const newEntry = emptyEntry();
    day.entries.push(newEntry);
    await saveDailyData(ymd);
    const tbody = document.getElementById('entry-tbody');
    if (tbody) {
      const tr = buildEntryTr(ymd, day.entries.length - 1, newEntry);
      tbody.appendChild(tr);
      tr.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } else {
      renderDailyView(ymd);
    }
  }

  async function removeEntry(tr) {
    const tbody = tr.closest('tbody') || document.getElementById('entry-tbody');
    const i = parseInt(tr.dataset.idx, 10);
    const day = getOrCreateDay(currentDate);
    if (isNaN(i) || i < 0 || i >= day.entries.length) return;
    day.entries.splice(i, 1);
    await saveDailyData(currentDate);
    tr.remove();
    if (tbody) {
      [...tbody.querySelectorAll('tr')].forEach((row, idx) => {
        row.dataset.idx = idx;
        row.cells[0].textContent = idx + 1;
      });
    }
  }

  function clearDay(ymd) {
    showModal('クリア確認', `${formatDateJa(ymd)} のデータをすべて削除します。`, async () => {
      delete dailyData[ymd];
      try { await ajax('tenrec_daily_delete', { ymd }); } catch (e) { console.error(e); }
      renderDailyView(ymd);
    });
  }

  async function copyFromYesterday(ymd) {
    const d = ymdToDate(ymd);
    d.setDate(d.getDate() - 1);
    const prev = dateToYMD(d);
    // 前日データが未取得なら取得
    if (!dailyData[prev]) {
      showLoading(true);
      try {
        const data = await ajax('tenrec_daily_get_one', { ymd: prev });
        if (data) dailyData[prev] = data;
      } catch (e) { /* データなしとして扱う */ }
      showLoading(false);
    }
    if (!dailyData[prev] || !dailyData[prev].entries || !dailyData[prev].entries.length) {
      alert('前日のデータがありません。');
      return;
    }
    const day = getOrCreateDay(ymd);
    const prevDay = dailyData[prev];
    day.supervisor = prevDay.supervisor;
    day.manager = prevDay.manager;
    day.manager2 = prevDay.manager2;
    day.helper = prevDay.helper;
    day.helper2 = prevDay.helper2;
    // 車番・運転者・行き先・アルコール使用有無・確認事項・執行者は引き継ぎ、点呼方法・時間・測定結果・指示事項は空に戻す
    day.entries = JSON.parse(JSON.stringify(prevDay.entries)).map(e => {
      const copy = Object.assign({}, e);
      PFXS.forEach(p => { copy[p + 'Method'] = ''; copy[p + 'Time'] = ''; copy[p + 'AlcoVal'] = '0'; });
      copy.note = '';
      return copy;
    });
    await saveDailyData(ymd);
    renderDailyView(ymd);
  }

  // ── 執行者の自動補完 ──
  function resolveExec(ymd, timeStr) {
    const isSunday = ymdToDate(ymd).getDay() === 0;
    const toMin = t => { if (!t) return null; const [h, m] = t.split(':').map(Number); return h * 60 + m; };
    const tMin = toMin(timeStr);
    for (const exec of execMaster) {
      if (exec.day === '月～土' && isSunday) continue;
      if (exec.day === '日曜日' && !isSunday) continue;
      if (exec.start && exec.end && tMin !== null) {
        const sMin = toMin(exec.start), eMin = toMin(exec.end);
        if (eMin >= sMin) { if (tMin < sMin || tMin > eMin) continue; }
        else { if (tMin < sMin && tMin > eMin) continue; } // 日をまたぐ時間帯
      }
      return exec.name;
    }
    return '';
  }

  function autoFillExecs(ymd) {
    const day = getOrCreateDay(ymd);
    let changed = false;
    day.entries.forEach((e, i) => {
      PFXS.forEach(p => {
        if (!e[p + 'Exec'] && e[p + 'Time']) {
          e[p + 'Exec'] = resolveExec(ymd, e[p + 'Time']);
          if (e[p + 'Exec']) { setRowSelect(i, p + 'Exec', e[p + 'Exec']); changed = true; }
        }
      });
    });
    if (changed) saveDailyData(ymd);
  }

  // ── 月・日の移動 ──
  async function loadDailyView() {
    const val = document.getElementById('month-select').value;
    if (!val) return;
    const [y, m] = val.split('-');
    await ensureMonthLoaded(y + m);
    renderDailyView(y + m + '01');
  }

  async function moveDay(diff) {
    const d = ymdToDate(currentDate);
    d.setDate(d.getDate() + diff);
    const ymd = dateToYMD(d);
    await ensureMonthLoaded(ymd.slice(0, 6));
    renderDailyView(ymd);
  }

  // ── 確認モーダル ──
  function showModal(title, msg, onOk) {
    document.getElementById('modal-title').textContent = title;
    document.getElementById('modal-msg').textContent = msg;
    document.getElementById('modal-ok').onclick = () => { onOk(); closeModal(); };
    document.getElementById('modal').classList.add('open');
  }
  function closeModal() {
    document.getElementById('modal').classList.remove('open');
  }

  // ============================================================
  // 印刷・PDF出力（別ウィンドウ）
  // ============================================================
  function execSummary(day) {
    day = day || {};
    return `統括: ${day.supervisor || '　'} / 運行管理者: ${day.manager || '　'} ${day.manager2 || '　'} / 補助者: ${day.helper || '　'} ${day.helper2 || '　'}`;
  }

  function openPrintWin(docTitle, pages) {
    let bodyHTML = '';
    pages.forEach((page, pi) => {
      const isLast = pi === pages.length - 1;
      bodyHTML += `<div class="day-block${isLast ? ' last' : ''}">`;
      bodyHTML += `<div class="day-header"><span class="dt">${esc(page.title)}</span><span class="exec">${esc(page.execStr)}</span></div>`;
      bodyHTML += `<table id="tbl-${pi}">`;
      bodyHTML += `<colgroup><col style="width:14px"><col style="width:58px"><col style="width:46px"><col style="width:46px">`;
      for (let g = 0; g < 7; g++) bodyHTML += '<col><col><col><col><col><col>';
      bodyHTML += `<col style="width:44px"></colgroup>`;
      bodyHTML += `<thead><tr>
        <th class="bg-gray" rowspan="3">#</th>
        <th class="bg-gray" rowspan="3">登録車番<br>（車番）</th>
        <th class="bg-gray" rowspan="3">運転者名</th>
        <th class="bg-gray" rowspan="3">作業割当<br>（行き先）</th>`;
      GROUPS.forEach(g => { bodyHTML += `<th class="bg-${g.bg}" colspan="6">${g.label.replace(/　/g, '')}</th>`; });
      bodyHTML += '</tr><tr>';
      GROUPS.forEach(g => {
        bodyHTML += `<th class="bg-${g.bg}" rowspan="2">点呼方法</th><th class="bg-${g.bg}" colspan="2">アルコール検知器</th><th class="bg-${g.bg}" rowspan="2">確認事項<br>${g.k}</th><th class="bg-${g.bg}" rowspan="2">点呼時間</th><th class="bg-${g.bg}" rowspan="2">執行者</th>`;
      });
      bodyHTML += `<th class="bg-gray" rowspan="2">指示事項<br>報告事項<br>その他必要事項</th></tr><tr>`;
      GROUPS.forEach(g => { bodyHTML += `<th class="bg-${g.bg}">使用有無</th><th class="bg-${g.bg}">測定結果</th>`; });
      bodyHTML += '</tr></thead><tbody>';

      const entries = (page.entries || []).filter(e => e.car || e.driver || e.dest || PFXS.some(p => e[p + 'Time']));
      if (!entries.length) {
        bodyHTML += `<tr><td colspan="48" style="text-align:center;color:#aaa;padding:4px;">記録なし</td></tr>`;
      } else {
        entries.forEach((e, i) => {
          bodyHTML += `<tr><td>${i + 1}</td><td>${esc(e.car)}</td><td>${esc(e.driver)}</td><td>${esc(e.dest)}</td>`;
          PFXS.forEach(p => {
            bodyHTML += `<td>${esc(e[p + 'Method'])}</td><td>${esc(e[p + 'Alco'])}</td><td>${esc(e[p + 'AlcoVal'])}</td><td>${esc(e[p + 'Kakunin'])}</td><td>${esc(e[p + 'Time'])}</td><td>${esc(e[p + 'Exec'])}</td>`;
          });
          bodyHTML += `<td>${esc(e.note)}</td></tr>`;
        });
      }
      bodyHTML += '</tbody></table>';
      bodyHTML += `<div class="footer-note">注1：確認事項は、①酒気帯びの有無　②運転者の疾病、疲労等の状況、睡眠不足の状況　③日常点検の状況　④その他必要な事項（携帯用アルコール検知器、免許証、検査証、運行指示書、乗務記録、チャート紙等の携行状況等）　⑤自動車、道路及び運行の状況　⑥交替運転者に対する通告　⑦その他必要な事項（事故・違反・乗客の異常。遺失物等の有無及び乗務記録・チャート紙等の記載状況等）とする。<br>注2：点呼方法欄中、[対面]とは対面による点呼方法を示し、[電話]とは電話等での間接的な点呼方法を示す。<br>注3：記録は 00:00～24:00 の間に実施した各点呼の実施状況を記載すること。</div>`;
      bodyHTML += '</div>';
    });

    const win = window.open('', '_blank', 'width=1400,height=900');
    if (!win) { alert('ポップアップがブロックされました。ブラウザの設定で許可してください。'); return; }
    win.document.write(`<!DOCTYPE html><html><head>
<meta charset="utf-8"><title>${esc(docTitle)}</title>
<style>
  @import url('https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@400;700&family=IBM+Plex+Mono&display=swap');
  @page { margin: 5mm; }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html { height: 100%; }
  body { font-family: 'Noto Sans JP', sans-serif; background: #fff; color: #000; }
  .day-block { page-break-after: always; margin-bottom: 4px; }
  .day-block:last-child { page-break-after: auto; }
  .day-header { display: flex; justify-content: space-between; align-items: center;
    background: #f5f5f5; border: 1px solid #aaa; padding: 3px 6px; margin-bottom: 3px; }
  .day-header .dt { font-size: 10px; font-weight: 700; }
  .day-header .exec { font-size: 7.5px; color: #333; }
  .tbl-wrap { width: 100%; overflow: visible; }
  table { border-collapse: collapse; table-layout: auto; white-space: nowrap; }
  th, td { border: 1px solid #aaa; padding: 1px 2px; font-size: 6.5px;
    vertical-align: middle; text-align: center; line-height: 1.3; }
  th { font-weight: 600; word-break: keep-all; white-space: normal; }
  td { white-space: nowrap; }
  th.bg-blue  { background: #dde8ff; }
  th.bg-green { background: #ddffd8; }
  th.bg-red   { background: #ffddd8; }
  th.bg-gray  { background: #eeeeee; }
  .footer-note { font-size: 6px; color: #333; line-height: 1.7; margin-top: 4px;
    border-top: 1px solid #bbb; padding-top: 3px; white-space: normal; }
  @media print {
    body { margin: 0; padding: 0; }
    .tbl-wrap { width: 100vw; overflow: hidden; }
    table { width: 100% !important; table-layout: fixed !important; }
    th, td { font-size: 5.5px !important; padding: 1px !important; }
  }
</style>
</head><body>
${bodyHTML}
<script>
window.onload = function() {
  // 画面表示時：テーブル実幅に合わせる（印刷時はブラウザの「用紙に合わせる」で縮小）
  var tables = document.querySelectorAll('table');
  var maxW = 0;
  tables.forEach(function (t) { maxW = Math.max(maxW, t.scrollWidth); });
  if (maxW > 0) document.body.style.minWidth = maxW + 'px';
  window.onbeforeprint = function() { document.body.style.minWidth = ''; };
  setTimeout(function () { window.print(); window.close(); }, 800);
};
<\/script>
</body></html>`);
    win.document.close();
  }

  function printDaily() {
    const day = dailyData[currentDate] || {};
    const titleStr = `${currentDate.slice(0, 4)}-${currentDate.slice(4, 6)}-${currentDate.slice(6, 8)}　${formatDateJa(currentDate)}`;
    openPrintWin('日次点呼記録　' + titleStr, [{
      title: titleStr, execStr: execSummary(day), entries: day.entries || [], ymd: currentDate
    }]);
  }

  function showPrintMonthModal() {
    document.getElementById('print-month-select').value = currentDate.slice(0, 4) + '-' + currentDate.slice(4, 6);
    document.getElementById('print-month-modal').classList.add('open');
  }
  function closePrintMonthModal() {
    document.getElementById('print-month-modal').classList.remove('open');
  }

  async function printMonth() {
    const ym = document.getElementById('print-month-select').value;
    const scope = document.getElementById('print-month-scope').value;
    if (!ym) { alert('月を選択してください。'); return; }
    closePrintMonthModal();

    const [y, m] = ym.split('-').map(Number);
    const ymStr = String(y) + String(m).padStart(2, '0');
    await ensureMonthLoaded(ymStr);

    const pages = [];
    for (let d = 1; d <= getDaysInMonth(y, m); d++) {
      const ymd = ymStr + String(d).padStart(2, '0');
      const day = dailyData[ymd];
      if (scope === 'all' && (!day || !day.entries || !day.entries.length)) continue;
      const titleStr = `${warekiYear(y)}${m}月${d}日（${WEEKDAY_JA[ymdToDate(ymd).getDay()]}）`;
      pages.push({ title: titleStr, execStr: execSummary(day), entries: (day && day.entries) || [], ymd });
    }
    if (!pages.length) { alert(`${y}年${m}月にデータがありません。`); return; }
    openPrintWin(`月次点呼記録　${y}年${m}月`, pages);
  }

  async function initDailyPage() {
    document.getElementById('btn-load-month').addEventListener('click', loadDailyView);
    document.getElementById('btn-prev-day').addEventListener('click', () => moveDay(-1));
    document.getElementById('btn-next-day').addEventListener('click', () => moveDay(1));
    document.getElementById('btn-print-daily').addEventListener('click', printDaily);
    document.getElementById('btn-print-month-open').addEventListener('click', showPrintMonthModal);
    document.getElementById('btn-print-month-cancel').addEventListener('click', closePrintMonthModal);
    document.getElementById('btn-print-month').addEventListener('click', printMonth);
    document.getElementById('modal-cancel').addEventListener('click', closeModal);

    showLoading(true);
    try {
      [execMaster, vehicleMaster] = await Promise.all([
        ajax('tenrec_exec_get_list'),
        ajax('tenrec_vehicle_get_list'),
      ]);
      await loadMonthData(currentDate.slice(0, 6));
    } catch (e) {
      console.error('データ読み込みエラー:', e);
      alert('データの読み込みに失敗しました。ページを再読み込みしてください。');
    } finally {
      showLoading(false);
    }

    document.getElementById('month-select').value = currentDate.slice(0, 4) + '-' + currentDate.slice(4, 6);
    renderDailyView(currentDate);
  }

  // ============================================================
  // リスト集計
  // ============================================================
  // 乗務後点呼: g3=乗務後①, g5=乗務後②, g7=乗務後③（乗務前点呼は常に g1 を使用）
  const END_PREFIXES = ['g3', 'g5', 'g7'];
  const START_PREFIX = 'g1';
  let listRows = [];

  /** 最後に入力された乗務後点呼のプレフィックス（時間・方法のどちらかが入っているもの） */
  function getLastEndPrefix(entry) {
    for (const p of [...END_PREFIXES].reverse()) {
      if (entry[p + 'Time'] || entry[p + 'Method']) return p;
    }
    return null;
  }

  async function buildList() {
    const from = document.getElementById('list-from').value;
    const to = document.getElementById('list-to').value;
    if (!from || !to) { alert('期間を指定してください。'); return; }

    showLoading(true);
    try {
      const [ty, tm] = to.split('-').map(Number);
      const data = await ajax('tenrec_daily_get_range', {
        from: from.replace('-', '') + '01',
        to: to.replace('-', '') + String(getDaysInMonth(ty, tm)).padStart(2, '0'),
      });
      Object.assign(dailyData, data || {});
    } catch (e) { console.error(e); }
    showLoading(false);

    const rows = [];
    for (const [ymd, day] of Object.entries(dailyData).sort()) {
      const ym = ymd.slice(0, 4) + '-' + ymd.slice(4, 6);
      if (ym < from || ym > to) continue;
      for (const e of (day.entries || [])) {
        if (!e.car && !e.driver) continue;
        const lastEndPfx = getLastEndPrefix(e);
        rows.push({
          date: ymd,
          car: e.car,
          driver: e.driver,
          dest: e.dest,
          startTime: e[START_PREFIX + 'Time'] || '',
          startMethod: e[START_PREFIX + 'Method'] || '',
          endTime: lastEndPfx ? (e[lastEndPfx + 'Time'] || '') : '',
          endMethod: lastEndPfx ? (e[lastEndPfx + 'Method'] || '') : '',
          supervisor: day.supervisor,
          manager: day.manager,
          manager2: day.manager2,
          helper: day.helper,
          helper2: day.helper2,
        });
      }
    }

    // 統計カード
    const cars = [...new Set(rows.map(r => r.car).filter(Boolean))];
    const days = [...new Set(rows.map(r => r.date))];
    document.getElementById('list-stats').innerHTML = `
      <div class="stat-card"><div class="stat-num">${rows.length}</div><div class="stat-label">総レコード数</div></div>
      <div class="stat-card"><div class="stat-num">${days.length}</div><div class="stat-label">稼働日数</div></div>
      <div class="stat-card"><div class="stat-num">${cars.length}</div><div class="stat-label">車番数</div></div>
      <div class="stat-card"><div class="stat-num">${rows.filter(r => r.startMethod === '対面').length}</div><div class="stat-label">乗務前対面点呼</div></div>
      <div class="stat-card"><div class="stat-num">${rows.filter(r => r.endMethod === '対面').length}</div><div class="stat-label">乗務後対面点呼</div></div>`;

    if (!rows.length) {
      document.getElementById('list-content').innerHTML = '<div class="alert alert-warn">該当期間のデータがありません。</div>';
      return;
    }
    listRows = rows;

    const cell = v => esc(v || '—');
    let html = `<div class="tbl-wrap"><table>
      <thead><tr>
        <th>日付</th><th>車番</th><th>運転者</th><th>行き先</th>
        <th>乗務前点呼時間</th><th>乗務後点呼時間</th>
        <th>統括管理者</th><th>運行管理者</th><th>運行管理者②</th><th>補助者</th><th>補助者②</th>
      </tr></thead><tbody>`;
    for (const r of rows) {
      html += `<tr>
        <td class="td-mono">${r.date.slice(0, 4)}/${r.date.slice(4, 6)}/${r.date.slice(6, 8)}</td>
        <td>${cell(r.car)}</td><td>${cell(r.driver)}</td><td>${cell(r.dest)}</td>
        <td class="td-mono">${cell(r.startTime)}</td><td class="td-mono">${cell(r.endTime)}</td>
        <td>${cell(r.supervisor)}</td><td>${cell(r.manager)}</td><td>${cell(r.manager2)}</td>
        <td>${cell(r.helper)}</td><td>${cell(r.helper2)}</td>
      </tr>`;
    }
    html += '</tbody></table></div>';
    document.getElementById('list-content').innerHTML = html;
  }

  function exportListCSV() {
    if (!listRows.length) { alert('先に集計を実行してください。'); return; }
    const header = ['日付', '車番', '運転者', '行き先', '乗務前点呼時間', '乗務後点呼時間', '統括管理者', '運行管理者', '運行管理者②', '補助者', '補助者②'];
    const lines = [header.join(',')];
    for (const r of listRows) {
      lines.push([
        `${r.date.slice(0, 4)}/${r.date.slice(4, 6)}/${r.date.slice(6, 8)}`,
        r.car, r.driver, r.dest, r.startTime, r.endTime,
        r.supervisor, r.manager, r.manager2, r.helper, r.helper2,
      ].map(v => `"${String(v || '').replace(/"/g, '""')}"`).join(','));
    }
    downloadCSV(lines.join('\n'), `点呼記録リスト_${new Date().toISOString().slice(0, 10)}.csv`);
  }

  function initListPage() {
    document.getElementById('list-from').value = thisMonthValue();
    document.getElementById('list-to').value = thisMonthValue();
    document.getElementById('btn-build-list').addEventListener('click', buildList);
    const csvBtn = document.getElementById('btn-export-list');
    if (csvBtn && CAN_EDIT) csvBtn.addEventListener('click', exportListCSV);
  }

  // ============================================================
  // 日常点検表
  // ※ チェック状態は保存されない（画面を開いている間だけ保持）。従来どおりの仕様。
  // ============================================================
  const INSPECT_ITEMS = [
    { group: '運転者席', items: ['エンジンのかかり具合、異音', 'ブレーキ・ペダルの踏みしろ、効き具合', '駐車ブレーキ・レバーの引きしろ', '空気圧力計の上がり具合', 'ブレーキ・バルブの排気音', '方向指示器の点滅具合', 'ウインドウ・ウォッシャの噴射状態', 'ワイパーの払拭状態'] },
    { group: '車の周り', items: ['タイヤの空気圧', 'タイヤの亀裂・損傷', 'タイヤの異常な磨耗', 'タイヤの溝の深さ', '灯火類の点灯・点滅、汚れ・損傷', '車体の損傷'] },
    { group: 'エンジンルーム', items: ['冷却水の量', 'ブレーキ液の量', 'エンジンオイルの量', 'バッテリー液の量', 'ファンベルトのゆるみ・損傷'] },
  ];
  const inspectChecks = {};   // { 'inspect_YYYY-MM_車番': { 'YYYYMMDD_区分_番号': bool } }
  let inspectState = null;    // { ym, car, key }

  function monthDays(ym) {
    const [y, m] = ym.split('-').map(Number);
    const list = [];
    for (let d = 1; d <= getDaysInMonth(y, m); d++) {
      list.push({ d, ymd: String(y) + String(m).padStart(2, '0') + String(d).padStart(2, '0') });
    }
    return list;
  }

  /** その月に指定の車番が運行した日 { YYYYMMDD: entry } */
  function getCarDays(ym, car) {
    const carDays = {};
    monthDays(ym).forEach(({ ymd }) => {
      const day = dailyData[ymd];
      if (!day || !day.entries) return;
      const entry = day.entries.find(e => e.car === car);
      if (entry) carDays[ymd] = entry;
    });
    return carDays;
  }

  async function buildInspect() {
    const ym = document.getElementById('inspect-month').value;
    const car = document.getElementById('inspect-car').value;
    if (!ym || !car) { alert('月と車番を選択してください。'); return; }
    await ensureMonthLoaded(ym.replace('-', ''));

    const key = `inspect_${ym}_${car}`;
    if (!inspectChecks[key]) inspectChecks[key] = {};
    inspectState = { ym, car, key };
    renderInspect();
  }

  function renderInspect() {
    if (!inspectState) return;
    const { ym, car, key } = inspectState;
    const [y, m] = ym.split('-').map(Number);
    const days = monthDays(ym);
    const carDays = getCarDays(ym, car);
    const checks = inspectChecks[key];

    let html = `<div class="daily-section">
      <div class="card-title section-title">📋 日常点検表 — 車番：${esc(car)}（${y}年${m}月）</div>`;
    if (CAN_EDIT) {
      html += `<div class="inspect-actions">
        <button type="button" class="btn btn-secondary btn-sm" data-inspect-action="check-all">✅ 全てチェック</button>
        <button type="button" class="btn btn-danger btn-sm" data-inspect-action="clear-all">✕ 全てクリア</button>
        <span class="inspect-hint">（クリックで✔/—切替）</span>
      </div>`;
    }
    html += `<div class="tbl-wrap"><table class="inspect-tbl"><thead><tr>
      <th class="inspect-group-th">区分</th><th>点検項目</th>`;
    days.forEach(({ d, ymd }) => {
      html += `<th class="inspect-day-th${carDays[ymd] ? ' is-ran' : ''}">${d}</th>`;
    });
    html += '</tr></thead><tbody>';
    INSPECT_ITEMS.forEach(group => {
      group.items.forEach((item, gi) => {
        html += '<tr>';
        if (gi === 0) html += `<td rowspan="${group.items.length}" class="inspect-group">${esc(group.group)}</td>`;
        html += `<td class="nowrap">${esc(item)}</td>`;
        days.forEach(({ ymd }) => {
          const ck = checks[`${ymd}_${group.group}_${gi}`];
          html += carDays[ymd]
            ? `<td class="check-mark${CAN_EDIT ? ' is-editable' : ''}" data-check="${esc(ymd + '_' + group.group + '_' + gi)}">${ck ? '✔' : '—'}</td>`
            : '<td class="no-run">·</td>';
        });
        html += '</tr>';
      });
    });
    html += '</tbody></table></div>';
    if (CAN_EDIT) {
      html += `<div class="inspect-footer"><button type="button" class="btn btn-secondary" data-inspect-action="export">💾 CSV出力</button></div>`;
    }
    html += '</div>';
    document.getElementById('inspect-content').innerHTML = html;
  }

  function setAllChecks(val) {
    const { ym, car, key } = inspectState;
    const carDays = getCarDays(ym, car);
    monthDays(ym).forEach(({ ymd }) => {
      if (!carDays[ymd]) return;
      INSPECT_ITEMS.forEach(g => g.items.forEach((_, gi) => {
        inspectChecks[key][`${ymd}_${g.group}_${gi}`] = val;
      }));
    });
    renderInspect();
  }

  function exportInspectCSV() {
    const { ym, car, key } = inspectState;
    const days = monthDays(ym);
    const checks = inspectChecks[key] || {};
    const carDays = getCarDays(ym, car);
    const lines = [['区分', '点検項目', ...days.map(({ d }) => d + '日')].join(',')];
    INSPECT_ITEMS.forEach(g => g.items.forEach((item, gi) => {
      const row = [g.group, item];
      days.forEach(({ ymd }) => {
        row.push(carDays[ymd] && checks[`${ymd}_${g.group}_${gi}`] ? '✔' : '');
      });
      lines.push(row.map(v => `"${v}"`).join(','));
    }));
    downloadCSV(lines.join('\n'), `日常点検表_${car}_${ym}.csv`);
  }

  async function initInspectPage() {
    document.getElementById('inspect-month').value = thisMonthValue();
    document.getElementById('btn-build-inspect').addEventListener('click', buildInspect);

    document.getElementById('inspect-content').addEventListener('click', ev => {
      if (!CAN_EDIT || !inspectState) return;
      const actionBtn = ev.target.closest('[data-inspect-action]');
      if (actionBtn) {
        const action = actionBtn.dataset.inspectAction;
        if (action === 'check-all') setAllChecks(true);
        if (action === 'clear-all') setAllChecks(false);
        if (action === 'export') exportInspectCSV();
        return;
      }
      const cell = ev.target.closest('td[data-check]');
      if (cell) {
        const checks = inspectChecks[inspectState.key];
        checks[cell.dataset.check] = !checks[cell.dataset.check];
        renderInspect();
      }
    });

    // 車番の選択肢：車両マスタ＋今月の点呼記録に出てくる車番
    showLoading(true);
    try {
      vehicleMaster = await ajax('tenrec_vehicle_get_list');
      await loadMonthData(currentDate.slice(0, 6));
    } catch (e) {
      console.error('データ読み込みエラー:', e);
    }
    showLoading(false);

    const fromMaster = vehicleMaster.map(carLabel).filter(Boolean);
    const fromDaily = Object.values(dailyData).flatMap(d => (d.entries || []).map(e => e.car)).filter(Boolean);
    const cars = [...new Set([...fromMaster, ...fromDaily])].sort();
    document.getElementById('inspect-car').innerHTML =
      '<option value="">— 車番を選択 —</option>' + cars.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
  }

  // ============================================================
  // マスタ管理
  // ============================================================
  let vehEditId = null;
  let csvPreview = [];

  const $ = id => document.getElementById(id);

  function refreshVehicleTypeDatalist() {
    const dl = $('veh-type-list');
    if (dl) dl.innerHTML = vehicleTypes.map(t => `<option value="${esc(t)}">`).join('');
  }

  function renderMasterTables() {
    // 執行者マスタ
    let html = `<div class="tbl-wrap"><table>
      <thead><tr><th>名前</th><th>曜日区分</th><th>開始</th><th>終了</th><th></th></tr></thead><tbody>`;
    if (!execMaster.length) html += '<tr><td colspan="5" class="td-empty">データなし</td></tr>';
    execMaster.forEach(e => {
      html += `<tr><td>${esc(e.name)}</td><td>${esc(e.day)}</td><td class="td-mono">${esc(e.start || '—')}</td><td class="td-mono">${esc(e.end || '—')}</td>
        <td><button type="button" class="btn btn-danger btn-sm" data-exec-delete="${Number(e.id)}">削除</button></td></tr>`;
    });
    html += '</tbody></table></div>';
    $('exec-table').innerHTML = html;

    // 車両・運転者マスタ
    html = `<div class="tbl-wrap"><table>
      <thead><tr>
        <th>ID</th><th>運輸支局</th><th>分類番号</th><th>用途区別</th>
        <th>一連指定番号</th><th>形状</th><th>乗務員</th><th>携帯電話番号</th><th></th>
      </tr></thead><tbody>`;
    if (!vehicleMaster.length) html += '<tr><td colspan="9" class="td-empty">データなし</td></tr>';
    vehicleMaster.forEach(v => {
      html += `<tr>
        <td class="td-mono">${esc(v.seq || '—')}</td>
        <td>${esc(v.bureau || '—')}</td>
        <td class="td-mono">${esc(v.classNo || '—')}</td>
        <td>${esc(v.usage || '—')}</td>
        <td class="td-mono">${esc(v.num || '—')}</td>
        <td>${esc(v.type || '—')}</td>
        <td>${esc(v.driver || '—')}</td>
        <td class="td-mono">${esc(v.tel || '—')}</td>
        <td class="nowrap">
          <button type="button" class="btn btn-secondary btn-sm btn-gap" data-vehicle-edit="${Number(v.id)}">編集</button>
          <button type="button" class="btn btn-danger btn-sm" data-vehicle-delete="${Number(v.id)}">削除</button>
        </td>
      </tr>`;
    });
    html += '</tbody></table></div>';
    $('vehicle-table').innerHTML = html;
  }

  function showTab(id, btn) {
    document.querySelectorAll('.tenrec-wrap .tab-content').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.tenrec-wrap .tab-btn').forEach(el => el.classList.remove('active'));
    $(id).classList.add('active');
    btn.classList.add('active');
  }

  // ── 執行者 ──
  async function addExec() {
    const name = $('exec-name').value.trim();
    if (!name) { alert('名前を入力してください。'); return; }
    const data = { name, day: $('exec-day').value, start: $('exec-start').value, end: $('exec-end').value };
    try {
      const res = await ajax('tenrec_exec_save', data);
      execMaster.push(Object.assign({ id: res.id }, data));
      $('exec-name').value = '';
      renderMasterTables();
    } catch (e) { alert('追加に失敗しました: ' + e.message); }
  }

  async function deleteExec(id) {
    try {
      await ajax('tenrec_exec_delete', { id });
      execMaster = execMaster.filter(e => e.id !== id);
      renderMasterTables();
    } catch (e) { alert('削除に失敗しました'); }
  }

  // ── 車両 ──
  async function saveVehicle() {
    const bureau = $('veh-bureau').value.trim();
    if (!bureau) { alert('運輸支局を入力してください。'); return; }

    const data = {
      seq: $('veh-seq').value.trim(),
      bureau,
      classNo: $('veh-class').value.trim(),
      usage: $('veh-usage').value.trim(),
      num: $('veh-num').value.trim(),
      type: $('veh-type').value,
      driver: $('veh-driver').value.trim(),
      tel: $('veh-tel').value.trim(),
    };

    // 新しい形状は選択肢に自動登録（失敗しても保存は続ける）
    if (data.type && !vehicleTypes.includes(data.type)) {
      try {
        const res = await ajax('tenrec_vehicle_type_add', { type: data.type });
        if (res.added) {
          vehicleTypes = res.types;
          refreshVehicleTypeDatalist();
        }
      } catch (e) {
        console.warn('形状の自動登録に失敗しました:', e.message);
      }
    }

    try {
      if (vehEditId !== null) {
        await ajax('tenrec_vehicle_save', { id: vehEditId, vehicle: data });
        const idx = vehicleMaster.findIndex(v => v.id === vehEditId);
        if (idx !== -1) vehicleMaster[idx] = Object.assign({ id: vehEditId }, data);
      } else {
        const res = await ajax('tenrec_vehicle_save', { vehicle: data });
        vehicleMaster.push(Object.assign({ id: res.id }, data));
      }
      cancelVehicleEdit();
      renderMasterTables();
    } catch (e) { alert('保存に失敗しました: ' + e.message); }
  }

  function editVehicle(id) {
    const v = vehicleMaster.find(x => x.id === id);
    if (!v) return;
    vehEditId = id;

    $('veh-seq').value = v.seq || '';
    $('veh-bureau').value = v.bureau || '';
    $('veh-class').value = v.classNo || '';
    $('veh-usage').value = v.usage || '';
    $('veh-num').value = v.num || '';
    $('veh-type').value = v.type || '低床冷蔵ウイング';
    $('veh-driver').value = v.driver || '';
    $('veh-tel').value = v.tel || '';
    $('veh-employee-code').value = '';
    $('veh-crew-code').value = '';
    $('veh-lookup-status').textContent = '';

    $('veh-form-title').textContent = '✏️ 車両・運転者マスタ（編集中）';
    $('veh-save-btn').textContent = '💾 更新';
    $('veh-cancel-btn').style.display = '';
    $('veh-form-card').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function cancelVehicleEdit() {
    vehEditId = null;
    ['veh-seq', 'veh-bureau', 'veh-class', 'veh-usage', 'veh-num', 'veh-driver', 'veh-tel', 'veh-employee-code', 'veh-crew-code']
      .forEach(id => { $(id).value = ''; });
    $('veh-lookup-status').textContent = '';
    $('veh-form-title').textContent = '🚛 車両・運転者マスタ（手動追加）';
    $('veh-save-btn').textContent = '＋ 追加';
    $('veh-cancel-btn').style.display = 'none';
  }

  async function deleteVehicle(id) {
    try {
      await ajax('tenrec_vehicle_delete', { id });
      vehicleMaster = vehicleMaster.filter(v => v.id !== id);
      renderMasterTables();
    } catch (e) { alert('削除に失敗しました'); }
  }

  /** 社員コード or 乗組員コードで氏名を検索してフォームにセット */
  async function lookupEmployee(codeType) {
    const codeVal = $(codeType === 'employee_code' ? 'veh-employee-code' : 'veh-crew-code').value.trim();
    const statusEl = $('veh-lookup-status');
    if (!codeVal) return;

    statusEl.textContent = '🔍 検索中...';
    statusEl.className = 'lookup-status';
    try {
      const res = await ajax('tenrec_lookup_employee', { [codeType]: codeVal });
      $('veh-driver').value = res.name;
      statusEl.textContent = `✅ ${res.name} を取得しました`;
      statusEl.className = 'lookup-status is-success';
    } catch (e) {
      statusEl.textContent = e.code === 'table_not_found' ? '⚠️ employee-manager が未有効化です'
        : e.code === 'not_found' ? '❌ 該当する社員が見つかりません'
          : '❌ 検索エラー';
      statusEl.className = 'lookup-status is-error';
    }
  }

  // ── 車両 CSV ──
  function parseCSV(text) {
    text = text.replace(/^﻿/, '');
    return text.split(/\r?\n/).filter(l => l.trim() !== '').map(line => {
      const cols = []; let cur = '', inQ = false;
      for (let i = 0; i < line.length; i++) {
        const ch = line[i];
        if (ch === '"') { if (inQ && line[i + 1] === '"') { cur += '"'; i++; } else inQ = !inQ; }
        else if (ch === ',' && !inQ) { cols.push(cur.trim()); cur = ''; }
        else cur += ch;
      }
      cols.push(cur.trim());
      return cols;
    });
  }

  function clearCSVPreview() {
    $('csv-preview').innerHTML = '';
    $('csv-file-input').value = '';
    csvPreview = [];
  }

  function handleVehicleCSV(input) {
    const file = input.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = e => {
      const rows = parseCSV(e.target.result);
      if (rows.length < 2) { $('csv-preview').innerHTML = '<div class="alert alert-warn">データ行が見つかりません。</div>'; return; }
      const preview = rows.slice(1).map((r, i) => ({
        seq: r[0] || String(i + 1), bureau: r[1] || '', classNo: r[2] || '', usage: r[3] || '',
        num: r[4] || '', type: r[5] || 'その他', driver: r[6] || '', tel: r[7] || ''
      })).filter(r => r.bureau || r.classNo || r.num);
      if (!preview.length) { $('csv-preview').innerHTML = '<div class="alert alert-warn">有効なデータが見つかりませんでした。</div>'; return; }
      csvPreview = preview;

      let html = `<div class="csv-preview-head">
        <span class="csv-preview-count">✅ ${preview.length}件を読み込みました。</span>
        <div class="csv-buttons">
          <button type="button" class="btn btn-secondary btn-sm" data-csv-action="cancel">✕ キャンセル</button>
          <button type="button" class="btn btn-primary btn-sm" data-csv-action="commit">💾 ${preview.length}件を登録</button>
        </div></div>
        <div class="tbl-wrap"><table><thead><tr>
          <th>ID</th><th>運輸支局</th><th>分類番号</th><th>用途区別</th><th>一連指定番号</th>
          <th>形状</th><th>乗務員</th><th>携帯電話番号</th><th>状態</th>
        </tr></thead><tbody>`;
      preview.forEach(r => {
        const key = [r.bureau, r.classNo, r.usage, r.num].join('_');
        const exists = vehicleMaster.some(v => [v.bureau, v.classNo, v.usage, v.num].join('_') === key);
        html += `<tr><td>${esc(r.seq)}</td><td>${esc(r.bureau || '—')}</td><td>${esc(r.classNo || '—')}</td>
          <td>${esc(r.usage || '—')}</td><td>${esc(r.num || '—')}</td><td>${esc(r.type)}</td>
          <td>${esc(r.driver || '—')}</td><td>${esc(r.tel || '—')}</td>
          <td><span class="badge ${exists ? 'badge-red' : 'badge-green'}">${exists ? '上書き' : '新規'}</span></td></tr>`;
      });
      html += '</tbody></table></div>';
      $('csv-preview').innerHTML = html;
    };
    reader.readAsText(file, 'UTF-8');
  }

  async function commitVehicleCSV() {
    showLoading(true);
    try {
      const res = await ajax('tenrec_vehicle_bulk', { items: csvPreview });
      vehicleMaster = await ajax('tenrec_vehicle_get_list');
      clearCSVPreview();
      $('csv-preview').innerHTML = `<div class="alert alert-success">✅ 登録完了：新規 ${Number(res.added)}件、更新 ${Number(res.updated)}件</div>`;
      renderMasterTables();
    } catch (e) {
      alert('登録に失敗しました: ' + e.message);
    } finally {
      showLoading(false);
    }
  }

  function downloadVehicleCSVTemplate() {
    downloadCSV('ID,運輸支局,分類番号,用途区別,一連指定番号,形状,乗務員,携帯電話番号\n1,青森,100,あ,1234,低床冷蔵ウイング,,\n', '車両マスタ_テンプレート.csv');
  }

  function exportVehicleCSV() {
    const header = 'ID,運輸支局,分類番号,用途区別,一連指定番号,形状,乗務員,携帯電話番号\n';
    const rows = vehicleMaster.map(v => [v.seq, v.bureau, v.classNo, v.usage, v.num, v.type, v.driver, v.tel]
      .map(x => `"${String(x || '').replace(/"/g, '""')}"`).join(',')).join('\n');
    downloadCSV(header + rows, `車両マスタ_${new Date().toISOString().slice(0, 10)}.csv`);
  }

  async function initMasterPage() {
    document.querySelectorAll('.tenrec-wrap .tab-btn').forEach(btn => {
      btn.addEventListener('click', () => showTab(btn.dataset.tab, btn));
    });
    $('btn-add-exec').addEventListener('click', addExec);
    $('veh-save-btn').addEventListener('click', saveVehicle);
    $('veh-cancel-btn').addEventListener('click', cancelVehicleEdit);
    $('veh-employee-code').addEventListener('blur', () => lookupEmployee('employee_code'));
    $('veh-crew-code').addEventListener('blur', () => lookupEmployee('crew_code'));
    $('csv-file-input').addEventListener('change', function () { handleVehicleCSV(this); });
    $('btn-csv-template').addEventListener('click', downloadVehicleCSVTemplate);
    $('btn-csv-export').addEventListener('click', exportVehicleCSV);

    $('exec-table').addEventListener('click', ev => {
      const btn = ev.target.closest('[data-exec-delete]');
      if (btn) deleteExec(Number(btn.dataset.execDelete));
    });
    $('vehicle-table').addEventListener('click', ev => {
      const editBtn = ev.target.closest('[data-vehicle-edit]');
      if (editBtn) { editVehicle(Number(editBtn.dataset.vehicleEdit)); return; }
      const delBtn = ev.target.closest('[data-vehicle-delete]');
      if (delBtn) deleteVehicle(Number(delBtn.dataset.vehicleDelete));
    });
    $('csv-preview').addEventListener('click', ev => {
      const btn = ev.target.closest('[data-csv-action]');
      if (!btn) return;
      if (btn.dataset.csvAction === 'cancel') clearCSVPreview();
      if (btn.dataset.csvAction === 'commit') commitVehicleCSV();
    });

    showLoading(true);
    try {
      [execMaster, vehicleMaster, vehicleTypes] = await Promise.all([
        ajax('tenrec_exec_get_list'),
        ajax('tenrec_vehicle_get_list'),
        ajax('tenrec_vehicle_type_get'),
      ]);
      refreshVehicleTypeDatalist();
    } catch (e) {
      console.error('データ読み込みエラー:', e);
      alert('データの読み込みに失敗しました。ページを再読み込みしてください。');
    } finally {
      showLoading(false);
    }
    renderMasterTables();
  }

  // ============================================================
  // 初期化
  // ============================================================
  document.addEventListener('DOMContentLoaded', () => {
    updateToday();
    const inits = { daily: initDailyPage, list: initListPage, inspect: initInspectPage, master: initMasterPage };
    if (inits[D.page]) inits[D.page]();
  });
})();
