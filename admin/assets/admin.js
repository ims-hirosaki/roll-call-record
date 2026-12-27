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
      fd.append(k, v instanceof Blob ? v : typeof v === 'object' ? JSON.stringify(v) : String(v));
    });

    let res, json;
    try {
      res = await fetch(D.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
    } catch (e) {
      throw new Error('サーバーに接続できません。通信状態を確認してください。');
    }
    try {
      json = await res.json();
    } catch (e) {
      throw new Error('通信エラー（' + res.status + '）');
    }
    if (!json || json.success !== true) {
      const data = (json && json.data) || {};
      const err = new Error(data.message || (json === -1 ? 'セッションの有効期限が切れました。ページを再読み込みしてください。' : '処理に失敗しました。'));
      err.code = data.code || '';
      err.detail = data.detail || null;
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
  let dailyData = {};          // { YYYYMMDD: { supervisor, manager, manager2, helper, helper2, entries:[...], updatedAt } }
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
      // 保存待ちの入力がある日は上書きしない
      const pending = new Set(saver.queue.map(q => q.ymd));
      Object.entries(data || {}).forEach(([ymd, day]) => { if (!pending.has(ymd)) dailyData[ymd] = Object.assign({ hidden: (dailyData[ymd] || {}).hidden }, day); });
      loadedMonths.add(ymStr);
      return true;
    } catch (e) {
      alert('データの読み込みに失敗しました。' + e.message);
      return false;
    }
  }

  /** 未取得の月なら取得する */
  async function ensureMonthLoaded(ymStr) {
    if (loadedMonths.has(ymStr)) return true;
    showLoading(true);
    const ok = await loadMonthData(ymStr);
    showLoading(false);
    return ok;
  }

  // ── マスタからの選択肢 ──
  function carLabel(v) {
    return [v.bureau, v.classNo, v.usage, v.num].filter(Boolean).join(' ');
  }
  function optionsHTML(values, selected) {
    // マスタから消えた値も、記録に残っていれば表示する
    if (selected && !values.includes(selected)) values = [...values, selected];
    return ['', ...values].map(v =>
      `<option value="${esc(v)}" ${v === selected ? 'selected' : ''}>${v ? esc(v) : '— 選択 —'}</option>`
    ).join('');
  }
  function carPlaceholder(usual) {
    return usual.length > 1 && roster.cars.length ? `— 選択（候補${usual.length}台）—` : '— 選択 —';
  }
  /** 車番の選択肢。その人のいつもの車番を先頭に出す */
  function carOptions(selected, usual) {
    if (!roster.cars.length) return optionsHTML(vehicleMaster.map(carLabel).filter(Boolean), selected);
    const other = new Set(roster.cars.filter(c => currentBase && c.base && c.base !== currentBase).map(c => c.label));
    const all = roster.cars.map(c => c.label);
    const opt = v => `<option value="${esc(v)}" ${v === selected ? 'selected' : ''}>${esc(v)}</option>`;
    const rest = all.filter(v => !usual.includes(v));
    if (selected && !usual.includes(selected) && !rest.includes(selected)) rest.push(selected);
    return `<option value="">${selected ? '— 選択 —' : carPlaceholder(usual)}</option>
      ${usual.length ? `<optgroup label="いつもの車番">${usual.map(opt).join('')}</optgroup>` : ''}
      <optgroup label="${esc(currentBase || 'そのほか')}">${rest.filter(v => !other.has(v)).map(opt).join('')}</optgroup>
      ${other.size ? `<optgroup label="ほかの拠点">${rest.filter(v => other.has(v)).map(opt).join('')}</optgroup>` : ''}`;
  }
  function driverOptions(selected) {
    return optionsHTML([...new Set(vehicleMaster.map(v => v.driver).filter(Boolean))], selected);
  }
  function execOptions(selected) {
    return optionsHTML([...new Set(execMaster.map(e => e.name).filter(Boolean))], selected);
  }

  // ============================================================
  // 日毎点呼記録
  // ============================================================
  const PFXS = ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7'];
  const MAX_DAY = 7;           // 「○日後」の上限（サーバー側 TENREC_Frame::MAX_DAY と同じ）
  const INITIAL_ROWS = 10;     // 社員マスタが使えないときに、画面に用意しておく空行の数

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
  const STAFF_LABELS = { supervisor: '統括管理者', manager: '運行管理者', manager2: '運行管理者②', helper: '補助者', helper2: '補助者②' };

  let currentDate = dateToYMD(new Date());
  const affById = new Map((D.affs || []).map(a => [a.id, a]));
  const currentSheet = affById.get(D.aff) || null; // 開いている表の所属（なし = 全所属。見る・印刷だけ）
  const currentBase = currentSheet ? currentSheet.base : ''; // その所属の拠点（車両のまとまり・共通の点呼執行者）
  let currentAff = '';         // 全所属を見ているときの絞り込み（所属の id。空 = 絞り込まない）
  let currentView = 'all';     // all = 選んだ社員と入力済みの行 / done = 入力済みだけ
  let roster = { people: {}, cars: [], affs: [] }; // 社員ごとのいつもの車番など

  /** 項目の今の値（以前のデータで項目がなければ空文字） */
  function val(entry, field) {
    const v = entry[field];
    return v === undefined || v === null ? '' : String(v);
  }

  function newRid() {
    const a = new Uint8Array(12);
    crypto.getRandomValues(a);
    return 'r' + [...a].map(b => b.toString(16).padStart(2, '0')).join('');
  }

  /**
   * 新しい運行記録 1 行（サーバー側 TENREC_Daily::empty_entry と同じ内容にすること）。
   * _local = まだ保存していない行。_roster = 社員一覧から出しているだけの行（入力すると外れ、保存される）
   */
  function emptyEntry() {
    const e = { rid: newRid(), _local: true, car: '', driver: '', dest: '' };
    PFXS.forEach(p => {
      e[p + 'Method'] = ''; e[p + 'Alco'] = '有'; e[p + 'AlcoVal'] = '0';
      e[p + 'Kakunin'] = ''; e[p + 'Time'] = ''; e[p + 'Exec'] = ''; e[p + 'Day'] = '';
    });
    e.note = ''; e.empId = ''; e.empCode = ''; e.base = ''; e.affId = '';
    return e;
  }

  function getOrCreateDay(ymd) {
    if (!dailyData[ymd]) {
      dailyData[ymd] = { supervisor: '', manager: '', manager2: '', helper: '', helper2: '', staff: {}, entries: [] };
    }
    return dailyData[ymd];
  }
  const isSheetKey = key => /^a\d+$/.test(key);
  /** 点呼執行者を保存するキー（サーバー側 TENREC_Sheet::staff_key と同じ）。分けた日からは所属のもの、ほかは拠点で共通のもの */
  function staffKey(ymd, day, sheet) {
    const key = 'a' + sheet.id;
    // 点呼の対象から外した所属の過去の記録は、行に残っている拠点の執行者を出す
    if (sheet.closed && !(day && day.staff && day.staff[key])) return (((day && day.entries) || []).find(e => sheetOf(e) === sheet.id && e.base) || {}).base || '';
    return (day && day.staff && day.staff[key]) || (sheet.own && ymd >= sheet.own) ? key : sheet.base;
  }
  /** 点呼執行者。拠点ごとの記録がない日（v2.5.0 以前）は、全拠点共通だった記録を使う */
  function staffOf(day, key) {
    const src = (day && day.staff && day.staff[key]) || (isSheetKey(key) ? {} : day) || {};
    return Object.fromEntries(Object.keys(STAFF_LABELS).map(f => [f, src[f] || '']));
  }
  function findEntry(ymd, rid) {
    return getOrCreateDay(ymd).entries.find(e => e.rid === rid);
  }

  // ── 実施日（稼働日から何日後か） ──
  function shiftYmd(ymd, days) {
    const d = ymdToDate(ymd);
    d.setDate(d.getDate() + days);
    return dateToYMD(d);
  }
  function mdLabel(ymd) {
    return Number(ymd.slice(4, 6)) + '/' + Number(ymd.slice(6, 8));
  }
  function dayName(n) {
    return ['当日', '翌日', '翌々日'][n] || n + '日後';
  }
  /** 稼働日の0時からの分数。未入力なら null */
  function pointMinutes(entry, p) {
    const m = /^(\d{1,2}):(\d{2})/.exec(val(entry, p + 'Time'));
    return m ? (Number(val(entry, p + 'Day')) || 0) * 1440 + Number(m[1]) * 60 + Number(m[2]) : null;
  }
  /** 26:30 形式 */
  function hm(min) {
    return min === null ? '' : String(Math.floor(min / 60)).padStart(2, '0') + ':' + String(min % 60).padStart(2, '0');
  }

  // ── ダイアログ ──
  /**
   * @param {{title, message, buttons:[value,label,class][], input?:string}} o input を指定すると入力欄を出す
   * @returns {Promise<{value, text}>} 閉じた場合の value は最初のボタンの値
   */
  function dialog(o) {
    return new Promise(resolve => {
      const bg = document.createElement('div');
      bg.className = 'modal-bg open';
      bg.innerHTML = `<div class="modal" role="dialog" aria-modal="true">
        <h3>${esc(o.title)}</h3><p class="modal-msg tenrec-prewrap">${esc(o.message)}</p>
        ${o.input ? `<div class="form-group modal-field"><label for="tenrec-dialog-input">${esc(o.input)}</label><input type="text" id="tenrec-dialog-input" maxlength="200"></div>` : ''}
        <div class="modal-actions">${o.buttons.map(([, label, cls], i) => `<button type="button" class="btn ${cls}" data-i="${i}">${esc(label)}</button>`).join('')}</div></div>`;
      const input = bg.querySelector('input');
      const close = i => { bg.remove(); resolve({ value: o.buttons[i][0], text: input ? input.value.trim() : '' }); };
      bg.addEventListener('click', ev => {
        if (ev.target.dataset.i === undefined) return;
        const i = Number(ev.target.dataset.i);
        if (i > 0 && input && !input.value.trim()) { input.focus(); input.classList.add('is-invalid'); return; }
        close(i);
      });
      bg.addEventListener('keydown', ev => { if (ev.key === 'Escape') close(0); });
      document.querySelector('.tenrec-wrap').appendChild(bg);
      (input || bg.querySelector('.modal-actions button:last-child')).focus();
    });
  }

  /** 理由を入力してもらう。取り消したら null */
  async function askReason(title, message) {
    const r = await dialog({ title, message, input: '理由（必須）', buttons: [['', 'キャンセル', 'btn-secondary'], ['ok', 'OK', 'btn-primary']] });
    return r.value ? r.text : null;
  }

  // ── 項目名（履歴・確認画面用） ──
  const POINT_LABELS = { Method: '点呼方法', Alco: '検知器の使用', AlcoVal: '測定結果', Kakunin: '確認事項', Time: '点呼時間', Day: '実施日', Exec: '執行者' };
  const FIELD_LABELS = Object.assign({ car: '車番', driver: '運転者', empCode: '社員コード', dest: '行き先', affId: '所属の表', base: '拠点', note: '指示事項' }, STAFF_LABELS);
  function fieldLabel(f) {
    const m = /^g([1-7])([A-Za-z]+)$/.exec(f);
    if (!m) return FIELD_LABELS[f] || f;
    return `${m[1]}回目（${GROUPS[m[1] - 1].label.replace(/　/g, '').replace('点呼', '')}）${POINT_LABELS[m[2]] || m[2]}`;
  }
  function affName(id) {
    return affById.has(String(id)) ? affById.get(String(id)).name : `所属ID ${id}`;
  }
  function fieldText(f, v) {
    if (v === '' || v === null || v === undefined) return '（空欄）';
    if (f === 'affId') return v === '0' ? '（決まっていない）' : affName(v);
    return /^g[1-7]Day$/.test(f) ? dayName(Number(v)) : String(v);
  }

  // ============================================================
  // 保存（変更した項目だけを、1件ずつ順番に送る）
  // ============================================================
  const saver = { queue: [], busy: false, error: '' };

  function setStatus() {
    const el = document.getElementById('save-status');
    if (!el) return;
    el.className = 'save-status' + (saver.error ? ' is-error' : saver.queue.length ? ' is-busy' : ' is-ok');
    if (saver.error) {
      el.innerHTML = `<strong>⚠ 保存できていません（${saver.queue.length}件）</strong><span>${esc(saver.error)}</span>
        <button type="button" class="btn btn-primary btn-sm" data-save="retry">再試行</button>
        <button type="button" class="btn btn-secondary btn-sm" data-save="discard">未保存の入力を取り消す</button>`;
    } else {
      el.textContent = saver.queue.length ? '保存中…' : '✓ 保存済み';
    }
  }

  function enqueue(item) {
    if (!CAN_EDIT) return;
    saver.queue.push(item);
    setStatus();
    pump();
  }

  function sendItem(item) {
    if (item.kind === 'staff') {
      const c = item.changes[item.field];
      return ajax('tenrec_daily_save_staff', { ymd: item.ymd, aff: D.aff, field: item.field, from: c.from, to: c.to });
    }
    const e = findEntry(item.ymd, item.rid);
    return ajax('tenrec_daily_save_row', {
      ymd: item.ymd, rid: item.rid, changes: item.changes, reason: item.reason || '', isNew: !e || e._local ? '1' : '0'
    });
  }

  async function pump() {
    if (saver.busy) return;
    saver.busy = true;
    while (saver.queue.length && !saver.error) {
      const item = saver.queue[0];
      try {
        const day = await sendItem(item);
        saver.queue.shift();
        applyServerDay(item.ymd, day);
      } catch (err) {
        if (err.code === 'reason_required') {
          const reason = await askReason('記録の訂正', err.message);
          if (reason) { item.reason = reason; continue; }
          saver.queue.shift();
          await refreshDay(item.ymd, true);
        } else if (err.code === 'conflict') {
          await resolveConflict(item, err.detail);
        } else {
          saver.error = err.message || '通信できませんでした。';
        }
      }
      setStatus();
    }
    saver.busy = false;
    setStatus();
    if (!saver.queue.length) refreshCheck();
  }

  async function resolveConflict(item, detail) {
    const current = (detail && detail.current) || {};
    const lines = Object.entries(current).filter(([f]) => !/Kakunin$/.test(f) && (f !== 'empId' || current.driver === undefined))
      .map(([f, v]) => `${fieldLabel(f)}\n　今の値：${fieldText(f, v)}\n　あなたの入力：${fieldText(f, item.changes[f].to)}`);
    const r = await dialog({
      title: 'ほかの人が先に変更しました',
      message: (detail && detail.by ? `変更した人：${detail.by}\n\n` : '') + lines.join('\n'),
      buttons: [['theirs', '今の値を残す', 'btn-secondary'], ['mine', '自分の入力で保存', 'btn-primary']]
    });
    if (r.value === 'mine') {
      Object.entries(current).forEach(([f, v]) => { item.changes[f].from = v; });
      return;
    }
    saver.queue.shift();
    // 食い違っていない項目は、そのまま保存する（時刻と実施日、社員と氏名は組で扱う）
    const drop = new Set(Object.keys(current));
    PFXS.forEach(p => { if (drop.has(p + 'Time') || drop.has(p + 'Day')) { drop.add(p + 'Time'); drop.add(p + 'Day'); } });
    if (drop.has('driver') || drop.has('empId')) { drop.add('driver'); drop.add('empId'); }
    drop.forEach(f => { delete item.changes[f]; });
    if (Object.keys(item.changes).length) saver.queue.unshift(item);
    await refreshDay(item.ymd, true);
  }

  async function onStatusClick(ev) {
    const act = ev.target.dataset.save;
    if (act === 'retry') { saver.error = ''; setStatus(); pump(); }
    if (act === 'discard') {
      const r = await dialog({ title: '未保存の入力を取り消す', message: `保存できていない ${saver.queue.length} 件の入力を取り消し、保存されている内容を表示します。`, buttons: [['', '戻る', 'btn-secondary'], ['ok', '取り消す', 'btn-danger']] });
      if (!r.value) return;
      const days = [...new Set(saver.queue.map(q => q.ymd))];
      saver.queue = []; saver.error = '';
      for (const ymd of days) await refreshDay(ymd, true);
      setStatus();
    }
  }

  /** サーバーの内容を取り込む。未送信の入力と、まだ保存していない空行は残す */
  function applyServerDay(ymd, server) {
    const local = getOrCreateDay(ymd);
    const byRid = new Map((server.entries || []).map(e => [e.rid, Object.assign({}, e)]));
    const pending = saver.queue.filter(q => q.ymd === ymd);
    const pendingRids = new Set(pending.filter(q => q.kind === 'row').map(q => q.rid));
    const merged = [];
    local.entries.filter(e => !e._roster).forEach(e => {
      if (byRid.has(e.rid)) { merged.push(byRid.get(e.rid)); byRid.delete(e.rid); }
      else if (e._local || pendingRids.has(e.rid)) merged.push(e);
    });
    // ほかの人が追加した行は、保存済みの行の後ろに入れる
    const added = [...byRid.values()];
    let at = merged.length;
    while (at > 0 && merged[at - 1]._local && !pendingRids.has(merged[at - 1].rid)) at--;
    merged.splice(at, 0, ...added);

    const day = { entries: merged, staff: Object.assign({}, server.staff), updatedAt: server.updatedAt, hidden: server.hidden || local.hidden };
    Object.keys(STAFF_LABELS).forEach(f => { day[f] = server[f] || ''; });
    pending.forEach(q => {
      const key = q.kind === 'staff' ? staffKey(ymd, day, currentSheet) : '';
      if (key) day.staff[key] = staffOf(day, key);
      const target = key ? day.staff[key] : merged.find(e => e.rid === q.rid);
      if (target) Object.entries(q.changes).forEach(([f, c]) => { target[f] = c.to; });
    });
    dailyData[ymd] = day;
    if (ymd === currentDate) syncRows();
  }

  /** 1日分を読み直す。失敗したら画面に出す */
  async function refreshDay(ymd, force) {
    if (!force && saver.queue.length) return;
    try {
      const data = await ajax('tenrec_daily_get_one', { ymd });
      if (force) {
        // 取り消した入力を画面からも消すため、値を入れたまま未保存になっている行を外す
        const queued = new Set(saver.queue.map(q => q.rid));
        const day = getOrCreateDay(ymd);
        day.entries = day.entries.filter(e => !e._local || queued.has(e.rid) || isBlank(e));
      }
      applyServerDay(ymd, data || { entries: [] });
      notice('');
    } catch (e) {
      notice('最新の内容を読み込めませんでした。' + e.message);
    }
  }

  function isBlank(e) {
    return !e.car && !e.driver && !e.dest && !e.note && !PFXS.some(p => e[p + 'Time'] || e[p + 'Method'] || e[p + 'Exec']);
  }

  /** 画面上部のお知らせ（読み込みの失敗など） */
  function notice(msg) {
    const el = document.getElementById('daily-notice');
    if (!el) return;
    el.textContent = msg;
    el.style.display = msg ? 'block' : 'none';
  }

  // ============================================================
  // 表示
  // ============================================================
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
        + subTh(g, 1, `確認事項<br>${g.k}`) + subTh(g, 1, '点呼時間<br>（実施日）') + subTh(g, 1, '点呼<br>執行者');
      r3 += subTh(g, 0, '') + subTh(g, 1, '使用有無') + subTh(g, 1, '測定結果') + subTh(g, 1, '') + subTh(g, 1, '') + subTh(g, 1, '');
    });
    return `<thead>
      <tr>
        <th rowspan="3">#</th>
        ${CAN_EDIT ? '<th rowspan="3"></th>' : ''}
        <th rowspan="3">所属の表</th>
        <th rowspan="3">運転者の所属</th>
        <th rowspan="3">登録車番<br>（車番）</th>
        <th rowspan="3" class="col-driver">運転者名</th>
        <th rowspan="3">作業割当<br>（行き先）</th>
        ${r1}
        <th rowspan="3">指示事項<br>報告事項<br>その他必要事項</th>
      </tr>
      <tr>${r2}</tr>
      <tr>${r3}</tr>
    </thead>`;
  }

  /** その行の表（所属の id）。所属の記録がない行は、運転者の所属とみなす。決まらなければ空（TENREC_Sheet::of と同じ） */
  function sheetOf(e) {
    if (val(e, 'affId')) return val(e, 'affId');
    const emp = entryEmployee(e);
    const aff = emp && affById.get(String(emp.affId));
    return aff && !aff.closed ? aff.id : '';
  }
  /** 開いている表の行か。所属が決まらない行は、見落とさないよう、同じ拠点のすべての表に出す */
  function inSheet(e) {
    if (!currentSheet) return true;
    const id = sheetOf(e);
    return id ? id === currentSheet.id : !currentSheet.closed && (!e.base || e.base === currentBase);
  }
  function isVisible(e) {
    return inSheet(e) && (!currentAff || sheetOf(e) === currentAff);
  }
  /** 一覧に並べる社員 */
  function sheetEmployees() {
    return currentSheet && !currentSheet.closed ? employees.filter(x => x.active && String(x.affId) === currentSheet.id) : [];
  }

  // ── 社員一覧（入力するまで保存しない行） ──
  function isHidden(ymd, empId) {
    return (getOrCreateDay(ymd).hidden || []).includes(Number(empId));
  }

  /** 社員ごとに決まった識別子を使う。2人が同時に同じ人の行へ入力しても、1行にまとまるようにするため */
  function rosterRid(empId, used) {
    let rid = 'e' + empId;
    for (let n = 2; used.has(rid); n++) rid = 'e' + empId + 'n' + n;
    return rid;
  }

  /** その日の行がまだない社員の行を、作り直す */
  function rebuildRoster(ymd) {
    const day = getOrCreateDay(ymd);
    day.entries = day.entries.filter(e => !e._roster);
    if (!employees.length || currentView === 'done' || day.hidden === undefined) return;
    const present = new Set(), usedCars = new Set(), used = new Set();
    day.entries.forEach(e => {
      const emp = entryEmployee(e);
      if (emp) present.add(emp.id);
      if (e.car) usedCars.add(e.car);
      used.add(e.rid);
    });
    sheetEmployees().forEach(emp => {
      const info = roster.people[emp.id] || { cars: [] };
      if (present.has(emp.id) || isHidden(ymd, emp.id)) return;
      // いつもの車番が1台に決まり、その日ほかの人が使っていないときだけ入れておく
      const car = info.cars.length === 1 && !usedCars.has(info.cars[0]) ? info.cars[0] : '';
      day.entries.push(Object.assign(emptyEntry(), {
        rid: rosterRid(emp.id, used), _roster: true, empId: String(emp.id), empCode: emp.code, driver: emp.name, car, base: currentBase, affId: currentSheet.id
      }));
    });
  }

  // ── 並び順（所属 → 社員コード → 社員を特定できない行 → 空行） ──
  const rowOrder = new Map();  // 表示中に行が動かないよう、最初に出したときの順番を覚えておく
  function naturalOrder(e) {
    const emp = entryEmployee(e);
    if (emp) return '0' + String(emp.affSort).padStart(5, '0') + '|' + emp.code.padStart(20, '0') + '|' + emp.id;
    return isBlank(e) ? '2' : '1';
  }
  function sortRows(list, keyOf) {
    return list.map((e, i) => ({ e, i, k: keyOf(e) }))
      .sort((a, b) => (a.k < b.k ? -1 : a.k > b.k ? 1 : a.i - b.i)).map(x => x.e);
  }
  /** 画面に出す行を、出す順で返す */
  function displayRows(ymd) {
    return sortRows(getOrCreateDay(ymd).entries.filter(isVisible), e => {
      if (!rowOrder.has(e.rid)) rowOrder.set(e.rid, naturalOrder(e));
      return rowOrder.get(e.rid);
    });
  }

  // ── 表示する社員の選択 ──
  /** 所属ごとにチェックを並べて選ぶ。外した人は、その日の一覧に出ない（同じ所属を開いている全員に反映される） */
  function openSelector() {
    const ymd = currentDate;
    const day = getOrCreateDay(ymd);
    if (day.hidden === undefined) { notice('表示する社員をまだ読み込めていません。「最新を表示」を押してください。'); return; }
    const entered = new Set(day.entries.filter(e => !e._roster).map(entryEmployee).filter(Boolean).map(x => x.id));
    const people = sheetEmployees();
    const groups = new Map();
    sortRows(people, x => naturalOrder({ empId: String(x.id) })).forEach(x => {
      const k = x.aff || '未所属';
      groups.set(k, [...(groups.get(k) || []), x]);
    });

    const bg = document.createElement('div');
    bg.className = 'modal-bg open';
    bg.innerHTML = `<div class="modal modal-wide" role="dialog" aria-modal="true" aria-label="表示する社員を選ぶ">
      <h3>👥 表示する社員を選ぶ　${esc(currentSheet.label)}　${formatDateJa(ymd)}</h3>
      <p class="modal-msg">チェックを外した人は、この日の一覧に出ません（この所属を開いている全員に反映）。入力済みの人は必ず表示されます。</p>
      <div class="pick-tools">
        <input type="search" id="pick-search" placeholder="氏名・社員コードで探す" aria-label="氏名・社員コードで探す">
        <button type="button" class="btn btn-secondary btn-sm" data-all="1">全員を選択</button>
        <button type="button" class="btn btn-secondary btn-sm" data-all="0">全員を解除</button>
        <span id="pick-count" class="row-count"></span>
      </div>
      <div class="pick-list">${[...groups].map(([aff, list]) => `<fieldset class="pick-group">
        <legend><label><input type="checkbox" data-group> ${esc(aff)}（${list.length}人）</label></legend>
        ${list.map(x => `<label class="pick-item" data-key="${esc(normName(x.name) + ' ' + x.code)}">
          <input type="checkbox" data-id="${x.id}" ${entered.has(x.id) ? 'checked disabled' : isHidden(ymd, x.id) ? '' : 'checked'}> ${esc(x.code)} ${esc(x.name)}${entered.has(x.id) ? '<small>入力済み</small>' : ''}</label>`).join('')}
      </fieldset>`).join('')}</div>
      <label class="pick-default"><input type="checkbox" id="pick-default"> この選択を、この所属の毎日の初期設定にする（ほかの日も、最初からこの人たちだけを表示。入力済みの人の初期設定は変わりません）</label>
      <p id="pick-error" class="alert alert-warn" role="alert" hidden></p>
      <div class="modal-actions"><button type="button" class="btn btn-secondary" data-close>キャンセル</button><button type="button" class="btn btn-primary" data-apply>この内容で表示</button></div></div>`;

    const boxes = [...bg.querySelectorAll('[data-id]')];
    const update = () => {
      bg.querySelectorAll('.pick-group').forEach(g => {
        const list = [...g.querySelectorAll('[data-id]')].filter(b => !b.disabled);
        const n = list.filter(b => b.checked).length;
        const head = g.querySelector('[data-group]');
        head.disabled = !list.length;
        head.checked = n === list.length;
        head.indeterminate = n > 0 && n < list.length;
      });
      bg.querySelector('#pick-count').textContent = `${boxes.filter(b => b.checked).length}／${boxes.length}人を表示`;
    };
    const setAll = (list, on) => list.forEach(b => { if (!b.disabled && b.closest('.pick-item').style.display !== 'none') b.checked = on; });
    bg.addEventListener('change', ev => {
      if (ev.target.dataset.group !== undefined) setAll([...ev.target.closest('.pick-group').querySelectorAll('[data-id]')], ev.target.checked);
      update();
    });
    bg.querySelector('#pick-search').addEventListener('input', function () {
      const q = normName(this.value);
      bg.querySelectorAll('.pick-group').forEach(g => {
        let any = false;
        g.querySelectorAll('.pick-item').forEach(el => { const hit = el.dataset.key.includes(q); el.style.display = hit ? '' : 'none'; any = any || hit; });
        g.style.display = any ? '' : 'none';
      });
    });
    bg.addEventListener('click', async ev => {
      if (ev.target.dataset.close !== undefined) { bg.remove(); return; }
      if (ev.target.dataset.all !== undefined) { setAll(boxes, ev.target.dataset.all === '1'); update(); return; }
      if (ev.target.dataset.apply === undefined) return;
      const free = boxes.filter(b => !b.disabled);
      // 変えた人だけを送る。その間に、ほかの人が変えた分を戻さないため
      const changed = free.filter(b => b.checked !== b.defaultChecked);
      const ids = list => list.map(b => Number(b.dataset.id));
      const err = bg.querySelector('#pick-error');
      ev.target.disabled = true;
      err.hidden = true;
      try {
        if (bg.querySelector('#pick-default').checked) {
          await ajax('tenrec_roster_set_default', { hide: ids(free.filter(b => !b.checked)), show: ids(free.filter(b => b.checked)) });
          Object.entries(dailyData).forEach(([d, v]) => { if (d !== ymd) v.hidden = undefined; }); // ほかの日は開いたときに読み直す
          // 初期設定が変わっても、この日が選んだとおりになるよう全員分を記録する
          day.hidden = await ajax('tenrec_roster_select', { ymd, hide: ids(free.filter(b => !b.checked)), show: ids(free.filter(b => b.checked)) });
        } else if (changed.length) {
          day.hidden = await ajax('tenrec_roster_select', { ymd, hide: ids(changed.filter(b => !b.checked)), show: ids(changed.filter(b => b.checked)) });
        }
        getOrCreateDay(ymd).hidden = day.hidden;
        bg.remove();
        notice('');
        if (ymd === currentDate) syncRows();
      } catch (e) {
        err.textContent = '保存できませんでした。' + e.message;
        err.hidden = false;
        ev.target.disabled = false;
      }
    });
    bg.addEventListener('keydown', ev => { if (ev.key === 'Escape') bg.remove(); });
    document.querySelector('.tenrec-wrap').appendChild(bg);
    update();
    bg.querySelector('#pick-search').focus();
  }

  function renderDailyView(ymd) {
    currentDate = ymd;
    getOrCreateDay(ymd);
    rowOrder.clear();
    const cont = document.getElementById('daily-content');

    cont.innerHTML = `
    <div class="date-header">
      <div>
        <div class="date-label">${ymd.slice(0, 4)}-${ymd.slice(4, 6)}-${ymd.slice(6, 8)}</div>
        <div class="date-sub">${formatDateJa(ymd)}　稼働日＝乗務前点呼をした日</div>
      </div>
      <div class="date-header-actions">
        <button type="button" class="btn btn-secondary btn-sm" id="btn-refresh-day">🔄 最新を表示</button>
        <button type="button" class="btn btn-secondary btn-sm" id="btn-history">🕘 訂正履歴</button>
        ${CAN_EDIT ? `<button type="button" class="btn btn-secondary btn-sm" id="btn-copy-prev" title="前日の車番・運転者・行き先を追加します。この日の行がある人と、表示しない人は追加しません">📋 前日コピー</button>
        <button type="button" class="btn btn-secondary btn-sm" id="btn-auto-exec" title="未入力の執行者欄をマスタの曜日・時間帯から自動補完">⚡ 執行者自動補完</button>
        <button type="button" class="btn btn-danger btn-sm" id="btn-clear-day">🗑 クリア</button>` : ''}
      </div>
    </div>

    <div id="daily-check"></div>
    <div id="daily-done"></div>

    <div class="daily-section">
      <div class="card-title section-title">👥 点呼執行者${currentSheet ? `（${esc(staffScope(ymd))}）` : ''}</div>
      ${currentBase ? '' : '<div id="staff-all"></div>'}
      <div class="form-row"${currentBase ? '' : ' hidden'}>
        ${Object.entries(STAFF_LABELS).map(([f, label]) => `<div class="form-group"><label>${label.replace('②', '')}</label><div data-staff="${f}"></div></div>`).join('')}
      </div>
    </div>

    <div class="daily-section">
      <div class="card-title section-title">🚛 運行記録一覧 <span id="row-count" class="row-count"></span>
        ${CAN_EDIT && employees.length ? '<button type="button" class="btn btn-primary btn-sm" id="btn-pick">👥 表示する社員を選ぶ</button>' : ''}</div>
      <div class="tbl-wrap entry-wrap">
        <table id="entry-table">${entryTheadHTML()}<tbody id="entry-tbody"></tbody></table>
      </div>
      ${CAN_EDIT ? '<button type="button" class="add-row-btn" id="add-row-btn">＋ 行を追加（同じ人の2台目・臨時の人など）</button>' : ''}
    </div>`;

    cont.querySelector('#btn-refresh-day').addEventListener('click', () => refreshDay(currentDate).then(refreshCheck));
    cont.querySelector('#btn-history').addEventListener('click', () => openHistory(currentDate));
    if (CAN_EDIT) {
      cont.querySelector('#btn-copy-prev').addEventListener('click', () => copyFromYesterday(currentDate));
      cont.querySelector('#btn-auto-exec').addEventListener('click', () => autoFillExecs(currentDate));
      cont.querySelector('#btn-clear-day').addEventListener('click', () => clearDay(currentDate));
      const pickBtn = cont.querySelector('#btn-pick');
      if (pickBtn) pickBtn.addEventListener('click', openSelector);
      cont.querySelector('#add-row-btn').addEventListener('click', () => {
        getOrCreateDay(currentDate).entries.push(newLocalEntry());
        syncRows();
        document.getElementById('entry-tbody').lastElementChild.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      });
    }
    // 入力中で差し替えを見送ったセルを、欄を離れたときに合わせる
    cont.querySelector('#entry-tbody').addEventListener('focusout', () => setTimeout(syncRows, 0));
    syncRows();
    setStatus();
    refreshCheck();
  }

  /** 点呼執行者の欄が、どこまで共通か */
  function staffScope(ymd) {
    return isSheetKey(staffKey(ymd, getOrCreateDay(ymd), currentSheet)) || currentSheet.closed ? currentSheet.name : currentBase + 'の所属で共通';
  }

  function newLocalEntry() {
    const e = emptyEntry();
    e.base = currentBase;
    e.affId = currentSheet.id;
    return e;
  }

  /** データの内容に画面の行を合わせる。変わっていない行と、入力中の行は触らない */
  function syncRows() {
    const tbody = document.getElementById('entry-tbody');
    if (!tbody) return;
    const day = getOrCreateDay(currentDate);

    if (CAN_EDIT && !employees.length) {
      for (let n = day.entries.filter(isVisible).length; n < INITIAL_ROWS; n++) day.entries.push(newLocalEntry());
    }
    rebuildRoster(currentDate);

    const staff = currentSheet ? staffOf(day, staffKey(currentDate, day, currentSheet)) : staffOf(day, '');
    document.querySelectorAll('[data-staff]').forEach(wrap => {
      const f = wrap.dataset.staff;
      if (wrap.dataset.value === staff[f] && wrap.firstChild) return;
      wrap.dataset.value = staff[f];
      wrap.replaceChildren(makeStaffSelEl(staff[f], f));
    });
    const staffAll = document.getElementById('staff-all');
    if (staffAll) staffAll.innerHTML = staffLines(currentDate, day, null).map(x => `<p>${esc(x)}</p>`).join('');

    const rows = new Map([...tbody.children].map(tr => [tr.dataset.rid, tr]));
    const shown = displayRows(currentDate);
    shown.forEach((e, i) => {
      let tr = rows.get(e.rid);
      rows.delete(e.rid);
      const sig = JSON.stringify(e) + needsStartDay(currentDate, e); // ほかの行が増えても、実施日の欄が変わる
      if (!tr) { tr = buildEntryTr(e); tr._sig = sig; } else if (tr._sig !== sig) tr._sig = patchRow(tr, e) ? sig : '';
      if (tbody.children[i] !== tr) tbody.insertBefore(tr, tbody.children[i] || null);
      tr.cells[0].textContent = i + 1;
    });
    rows.forEach(tr => tr.remove());

    const draft = shown.filter(e => e._roster).length;
    const done = shown.filter(e => !e._roster && !isBlank(e)).length;
    const present = new Set(day.entries.map(entryEmployee).filter(Boolean).map(x => x.id));
    const hidden = sheetEmployees().filter(x => !present.has(x.id) && isHidden(currentDate, x.id)).length;
    document.getElementById('row-count').textContent = `入力済み ${done}行` + (CAN_EDIT || draft ? `${currentView === 'done' ? '' : `　未入力 ${draft}人`}　表示していない ${hidden}人` : '');
  }

  /**
   * 値が変わったセルだけを差し替える。文字を入力している最中のセルは、欄を離れるまで触らない。
   * @returns {boolean} すべてのセルを合わせられたか
   */
  function patchRow(tr, e) {
    const fresh = buildEntryTr(e);
    let complete = true;
    tr.className = fresh.className;
    [...tr.cells].forEach((td, i) => {
      const next = fresh.cells[i];
      if (i === 0 || !next || td._sig === next._sig) return;
      const active = td.contains(document.activeElement) ? document.activeElement : null;
      if (active && active.tagName === 'INPUT') { complete = false; return; }
      const placeholder = document.createElement('td');
      next.replaceWith(placeholder);
      td.replaceWith(next);
      if (active) {
        const again = next.querySelector(`[data-field="${active.dataset.field}"]`);
        if (again) again.focus();
      }
    });
    return complete;
  }

  // ── 行の部品 ──
  function lockIfViewer(el) {
    if (!CAN_EDIT) el.disabled = true;
    return el;
  }

  function makeStaffSelEl(selected, field) {
    const s = document.createElement('select');
    s.className = 'tenrec-sel tenrec-sel-manager';
    s.innerHTML = execOptions(selected);
    s.addEventListener('change', function () {
      const day = getOrCreateDay(currentDate);
      const key = staffKey(currentDate, day, currentSheet);
      const staff = staffOf(day, key);
      const changes = { [field]: { from: staff[field], to: this.value } };
      staff[field] = this.value;
      day.staff = Object.assign({}, day.staff, { [key]: staff });
      enqueue({ kind: 'staff', ymd: currentDate, field, changes });
    });
    return lockIfViewer(s);
  }

  /** @param sig 表示内容を表す文字列。変わったときだけセルを作り直す */
  function makeTd(sig, ...children) {
    const td = document.createElement('td');
    td._sig = sig;
    children.forEach(c => c && td.appendChild(c));
    return td;
  }

  function makeSelectEl(html, className, rid, field) {
    const s = document.createElement('select');
    s.className = 'tenrec-sel ' + className;
    s.innerHTML = html;
    s.dataset.field = field;
    s.addEventListener('change', function () { updateEntry(currentDate, rid, { [field]: this.value }); });
    return lockIfViewer(s);
  }

  /**
   * 候補の多い選択欄。最初は今の値だけを入れておき、欄に触れたときに全候補を入れる。
   * 全行に全候補を入れると1日分で数万個になり、表示のたびにブラウザが止まるため。
   */
  function lazyOptions(s, value, label, html) {
    s.innerHTML = choiceOptions([[value, label]], value);
    const fill = () => {
      s.removeEventListener('pointerdown', fill);
      s.removeEventListener('focus', fill);
      s.innerHTML = html();
      s.value = value;
    };
    s.addEventListener('pointerdown', fill); // 候補の一覧が開く前に入れる
    s.addEventListener('focus', fill);       // キーボードでの移動
    return s;
  }

  function choiceOptions(choices, selected) {
    return choices.map(([v, t]) => `<option value="${esc(v)}" ${v === selected ? 'selected' : ''}>${esc(t)}</option>`).join('');
  }

  function makeTextInputEl(value, width, rid, field) {
    const inp = document.createElement('input');
    inp.type = 'text';
    inp.className = 'tenrec-inp';
    inp.value = value || '';
    inp.style.width = width;
    inp.dataset.field = field;
    inp.addEventListener('change', function () { updateEntry(currentDate, rid, { [field]: this.value }); });
    return lockIfViewer(inp);
  }

  /** 点呼時間。入力の途中で確認が出ないよう、欄を離れたときに確定する */
  function makeTimeInputEl(e, p) {
    const inp = document.createElement('input');
    inp.type = 'time';
    inp.className = 'tenrec-inp tenrec-inp-time';
    inp.value = val(e, p + 'Time');
    inp.dataset.field = p + 'Time';
    inp.addEventListener('blur', function () {
      const ymd = currentDate;
      setTimeout(() => commitTime(this, ymd, e.rid, p), 0); // 次の欄へ移ってから処理する
    });
    inp.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') this.blur(); });
    return lockIfViewer(inp);
  }

  /**
   * 同じ人の、点呼が入っているほかの行（途中で車両を替えた日は、車両ごとに行が分かれる）
   */
  function otherRows(ymd, e) {
    const emp = entryEmployee(e);
    return emp ? getOrCreateDay(ymd).entries.filter(o => o !== e && o.rid !== e.rid && !o._roster && PFXS.some(p => o[p + 'Time']) && entryEmployee(o) === emp) : [];
  }
  /** 1回目の乗務前点呼にも実施日が要る行か。1行だけの人は、その点呼をした日が稼働日なので要らない */
  function needsStartDay(ymd, e) {
    return !!val(e, 'g1Time') && (Number(val(e, 'g1Day')) > 0 || otherRows(ymd, e).length > 0);
  }

  /** 点呼を実施した日（当日・翌日…）。1回目の点呼には、車両を替えて行が分かれている人だけに出す */
  function makeDaySelEl(e, p) {
    if (!val(e, p + 'Time') || (p === 'g1' && !needsStartDay(currentDate, e))) return null;
    const cur = val(e, p + 'Day') || (p === 'g1' ? '0' : '');
    const choices = [];
    for (let n = 0; n <= MAX_DAY; n++) choices.push([String(n), `${dayName(n)} ${mdLabel(shiftYmd(currentDate, n))}`]);
    if (cur === '') choices.unshift(['', '⚠ 日付未確認']);
    const s = makeSelectEl(choiceOptions(choices, cur), 'tenrec-sel-day' + (cur === '' ? ' is-unset' : cur !== '0' ? ' is-next' : ''), e.rid, p + 'Day');
    s.setAttribute('aria-label', '点呼を実施した日');
    if (p === 'g1') {
      s.title = '途中で車両を替えたとき、この車両に乗る前の点呼をした日';
      s.addEventListener('change', ev => { // その行の後ろの点呼も、同じ日数だけ動かす
        ev.stopImmediatePropagation();
        const now = findEntry(currentDate, e.rid); // e は、この欄を作ったときの内容なので使わない
        if (now) updateEntry(currentDate, e.rid, startDayChanges(now, Number(s.value)));
      }, true);
    }
    return s;
  }

  // ── 運転者（社員マスタ） ──
  let employees = [];
  function normName(s) {
    return String(s || '').replace(/[\s\u3000\u00A0]+/g, '');
  }
  let empById = new Map(), empByName = new Map();
  function setEmployees(list) {
    employees = list;
    empById = new Map(list.map(x => [String(x.id), x]));
    empByName = new Map();
    list.forEach(x => { const k = normName(x.name); empByName.set(k, [...(empByName.get(k) || []), x]); });
  }
  function matchEmployees(name) {
    const key = normName(name);
    return (key && empByName.get(key)) || [];
  }
  /** 行の社員。社員コードのない以前の行は、氏名が1人だけに一致したときに限る */
  function entryEmployee(e) {
    if (val(e, 'empId')) return empById.get(val(e, 'empId')) || null;
    const hit = matchEmployees(e.driver);
    return hit.length === 1 ? hit[0] : null;
  }

  function makeDriverSelEl(e) {
    const s = document.createElement('select');
    s.dataset.field = 'driver';
    s.className = 'tenrec-sel tenrec-sel-entry w140';
    if (!employees.length) {
      // 社員マスタが使えない環境では、今までどおり氏名だけで選ぶ
      s.innerHTML = driverOptions(val(e, 'driver'));
      s.addEventListener('change', function () { updateEntry(currentDate, e.rid, { driver: this.value }); });
      return lockIfViewer(s);
    }
    const linked = val(e, 'empId');
    const label = x => `${x.code} ${x.name}${x.active ? '' : '（退職）'}`;
    let now = ['', '— 選択 —']; // 今の値
    if (linked) {
      now = [linked, empById.has(linked) ? label(empById.get(linked)) : '⚠ ' + e.driver];
    } else if (e.driver) {
      const n = matchEmployees(e.driver).length;
      if (n !== 1) s.classList.add('is-unset');
      now = ['keep', (n === 1 ? '' : '⚠ ') + e.driver + (n === 1 ? '' : n ? '（同姓同名）' : '（未照合）')];
    }
    lazyOptions(s, now[0], now[1], () => {
      const choices = [['', '— 選択 —']], others = [];
      if (now[0] === 'keep') choices.push(now);
      employees.filter(x => x.active || String(x.id) === linked).forEach(x => (currentSheet && x.active && String(x.affId) !== currentSheet.id ? others : choices).push([String(x.id), label(x)]));
      if (linked && !empById.has(linked)) choices.push(now);
      return choiceOptions(choices, now[0]) + (others.length ? `<optgroup label="ほかの所属">${choiceOptions(others, now[0])}</optgroup>` : '');
    });
    s.addEventListener('change', function () {
      if (this.value === 'keep') return;
      const emp = employees.find(x => String(x.id) === this.value);
      updateEntry(currentDate, e.rid, { empId: emp ? String(emp.id) : '', driver: emp ? emp.name : '' });
    });
    return lockIfViewer(s);
  }

  function buildEntryTr(e) {
    const tr = document.createElement('tr');
    tr.dataset.rid = e.rid;
    const rid = e.rid;
    const v = f => val(e, f);
    const emp = entryEmployee(e);
    tr.className = e._roster ? 'is-draft' : '';

    const numTd = document.createElement('td');
    numTd.className = 'td-mono td-center';
    tr.appendChild(numTd);

    if (CAN_EDIT && e._roster) {
      tr.appendChild(makeTd('draft')); // 未入力の行には、消すものがない
    } else if (CAN_EDIT) {
      const delBtn = document.createElement('button');
      delBtn.type = 'button';
      delBtn.className = 'btn btn-danger btn-sm';
      delBtn.textContent = '✕';
      delBtn.title = 'この行を削除';
      delBtn.addEventListener('click', () => removeEntry(currentDate, rid));
      tr.appendChild(makeTd('', delBtn));
    }
    const sheet = sheetOf(e);
    const affs = [...affById.values()].filter(a => !a.closed || a.id === sheet).map(a => [a.id, a.name]);
    if (sheet && !affById.has(sheet)) affs.push([sheet, affName(sheet)]);
    tr.appendChild(makeTd(sheet, makeSelectEl(choiceOptions([['', '⚠ 選んでください'], ...affs], sheet), 'tenrec-sel-entry w110' + (sheet || isBlank(e) ? '' : ' is-unset'), rid, 'affId')));
    const affSpan = document.createElement('span');
    affSpan.className = 'aff-cell';
    affSpan.textContent = emp ? emp.aff || '未所属' : '';
    tr.appendChild(makeTd(affSpan.textContent, affSpan));
    const usual = (emp && roster.people[emp.id] && roster.people[emp.id].cars) || [];
    tr.appendChild(makeTd(v('car') + '|' + usual.join('|'), lazyOptions(makeSelectEl('', 'tenrec-sel-entry w110', rid, 'car'), v('car'), v('car') || carPlaceholder(usual), () => carOptions(v('car'), usual))));
    const driverTd = makeTd(v('empId') + '|' + v('driver'), makeDriverSelEl(e));
    driverTd.className = 'col-driver';
    tr.appendChild(driverTd);
    tr.appendChild(makeTd(v('dest'), makeTextInputEl(v('dest'), '80px', rid, 'dest')));

    PFXS.forEach(p => {
      tr.appendChild(makeTd(v(p + 'Method'), makeSelectEl(choiceOptions([['', '—'], ['電話', '電話'], ['対面', '対面']], v(p + 'Method')), 'tenrec-sel-method', rid, p + 'Method')));
      tr.appendChild(makeTd(v(p + 'Alco') || '有', makeSelectEl(choiceOptions([['有', '有'], ['無', '無']], v(p + 'Alco') || '有'), 'tenrec-sel-alco', rid, p + 'Alco')));
      tr.appendChild(makeTd(v(p + 'AlcoVal') || '0', makeTextInputEl(v(p + 'AlcoVal') || '0', '36px', rid, p + 'AlcoVal')));
      const mark = document.createElement('span');
      mark.className = 'kakunin-cell';
      mark.textContent = v(p + 'Method') ? '〇' : '';
      tr.appendChild(makeTd(mark.textContent, mark));
      tr.appendChild(makeTd(v(p + 'Time') + '|' + v(p + 'Day') + '|' + (p === 'g1' && needsStartDay(currentDate, e)), makeTimeInputEl(e, p), makeDaySelEl(e, p)));
      tr.appendChild(makeTd(v(p + 'Exec'), lazyOptions(makeSelectEl('', 'tenrec-sel-entry w90', rid, p + 'Exec'), v(p + 'Exec'), v(p + 'Exec') || '— 選択 —', () => execOptions(v(p + 'Exec')))));
    });

    tr.appendChild(makeTd(v('note'), makeTextInputEl(v('note'), '100px', rid, 'note')));

    return tr;
  }

  /** 行の項目を変更して保存に回す。連動する項目もまとめて1回で保存する */
  function updateEntry(ymd, rid, values) {
    if (!CAN_EDIT) return;
    let entry = findEntry(ymd, rid);
    if (!entry) return;
    const next = Object.assign({}, values);
    const unsent = entry._local && !saver.queue.some(q => q.rid === rid);
    if (entry._roster) {
      if (next.empId === '') { syncRows(); return; } // 未入力の行の氏名を空にしても、保存するものがない
      const day = getOrCreateDay(ymd);
      if (next.empId && next.empId !== entry.empId) {
        // 氏名を別の人に変えた：この行をその人の行にする（元の人は、未入力の行として出し直す）
        const own = day.entries.find(e => e._roster && e.empId === next.empId);
        const used = new Set(day.entries.filter(e => !e._roster).map(e => e.rid));
        rid = own ? own.rid : rosterRid(next.empId, used);
        if (own) day.entries = day.entries.filter(e => e !== own);
        const moved = Object.assign({}, entry, { rid });
        rowOrder.set(rid, rowOrder.get(entry.rid));
        rowOrder.delete(entry.rid);
        day.entries[day.entries.indexOf(entry)] = moved;
        entry = moved;
      }
      entry._roster = false;
      ['driver', 'empId', 'car', 'affId'].forEach(f => { if (next[f] === undefined) next[f] = entry[f]; });
    }
    if (entry._local && entry.affId && next.affId === undefined) next.affId = entry.affId;

    PFXS.forEach(p => {
      // 点呼方法が選択されたら確認事項に〇（印刷にも使う）
      if (next[p + 'Method'] !== undefined) next[p + 'Kakunin'] = next[p + 'Method'] ? '〇' : '';
      // 点呼時間 → 執行者を自動補完（執行者が空のときだけ）
      if (next[p + 'Time'] && !entry[p + 'Exec']) {
        const exec = resolveExec(ymd, Number(next[p + 'Day']) || 0, next[p + 'Time']);
        if (exec) next[p + 'Exec'] = exec;
      }
    });

    // 車番 → 運転者を自動セット（運転者が空のときだけ）
    const owner = next.car && !entry.driver && next.driver === undefined && roster.cars.find(c => c.label === next.car && c.empId);
    if (owner && empById.has(String(owner.empId))) {
      next.empId = String(owner.empId);
      next.driver = empById.get(next.empId).name;
    } else if (next.car && !entry.driver && next.driver === undefined) {
      const vehicle = vehicleMaster.find(x => carLabel(x) === next.car);
      if (vehicle && vehicle.driver) {
        const hit = matchEmployees(vehicle.driver).filter(x => x.active);
        next.driver = hit.length === 1 ? hit[0].name : vehicle.driver;
        if (hit.length === 1) next.empId = String(hit[0].id);
      }
    }

    const changes = {};
    Object.entries(next).forEach(([f, to]) => {
      // まだ送っていない行の、画面側で入れておいた値は、保存前の値としては空
      const from = unsent && ['affId', 'driver', 'empId', 'car'].includes(f) ? '' : val(entry, f);
      if (from !== to) changes[f] = { from, to };
      entry[f] = to;
    });
    if (currentSheet && changes.affId && changes.affId.to && changes.affId.to !== currentSheet.id) notice(`${entry.driver || '1行'}の記録を「${affName(changes.affId.to)}」の表に移しました。この画面には出なくなります。`);
    if (Object.keys(changes).length) enqueue({ kind: 'row', ymd, rid, changes });
    syncRows();
  }

  /** 1回目の乗務前点呼の日を変えるときの、その行の点呼の実施日 */
  function startDayChanges(entry, day) {
    const move = day - (Number(val(entry, 'g1Day')) || 0), out = { g1Day: String(day) };
    PFXS.slice(1).forEach(q => {
      const cur = val(entry, q + 'Day');
      if (val(entry, q + 'Time') && cur !== '') out[q + 'Day'] = String(Math.min(MAX_DAY, Math.max(0, Number(cur) + move)));
    });
    return out;
  }

  /** prev（稼働日の0時からの分数）以降で、その時刻に最初になる日 */
  function autoDay(prev, time) {
    const [h, m] = time.split(':').map(Number);
    const day = Math.floor(prev / 1440);
    return day * 1440 + h * 60 + m < prev ? day + 1 : day;
  }

  /**
   * p の点呼を next に直すと「翌日」にする理由がなくなる、後ろの点呼の実施日。
   * もともと24時間を超えて選ばれていた日は、直す前の時刻から決まる日と違うので含めない。
   */
  function laterDays(entry, next, p) {
    const now = Object.assign({}, entry, next), out = {}, at = PFXS.indexOf(p);
    const last = e => Math.max(0, ...PFXS.slice(0, at + 1).map(q => pointMinutes(e, q)));
    let before = last(entry), after = last(now);
    PFXS.slice(at + 1).forEach(q => {
      const time = val(entry, q + 'Time'), day = val(entry, q + 'Day');
      if (!time) return;
      const to = autoDay(after, time);
      if (day !== '' && Number(day) === autoDay(before, time) && to < Number(day)) now[q + 'Day'] = out[q + 'Day'] = String(to);
      before = Math.max(before, pointMinutes(entry, q));
      after = Math.max(after, pointMinutes(now, q));
    });
    return out;
  }

  /** 時刻を保存する。後ろの点呼が「翌日」のまま残りそうなら、直すかどうかを確認する */
  async function saveTime(ymd, rid, p, next) {
    const entry = findEntry(ymd, rid);
    if (!entry) return;
    const later = laterDays(entry, next, p);
    const list = Object.keys(later).map(f => {
      const q = f.slice(0, 2);
      return `・${fieldLabel(q + 'Time')} ${val(entry, q + 'Time')}：${dayName(Number(val(entry, f)))} → ${dayName(Number(later[f]))}`;
    });
    if (list.length) {
      const r = await dialog({
        title: '実施した日の確認',
        message: `時刻を直したため、後ろの点呼の日も変わる可能性があります。\n${list.join('\n')}`,
        buttons: [['', '変えない', 'btn-secondary'], ['ok', '上のとおりに直す', 'btn-primary']]
      });
      if (r.value) Object.assign(next, later);
    }
    updateEntry(ymd, rid, next);
  }

  /**
   * 1回目の乗務前点呼の実施日。車両を替えて行が分かれている人だけ、翌日かどうかを確認する。
   * @returns {Promise<string|null>} 実施日（空 = 当日）。入力し直すなら null
   */
  async function askStartDay(ymd, entry, time) {
    const starts = otherRows(ymd, entry).filter(o => !(Number(val(o, 'g1Day')) > 0)).map(o => pointMinutes(o, 'g1')).filter(x => x !== null);
    if (!starts.length) return '';
    const first = Math.min(...starts), chosen = val(entry, 'g1Day');
    const early = pointMinutes({ g1Time: time }, 'g1') < first;
    if (Number(chosen) > 0 ? early : (chosen === '0' || !early)) return chosen;
    const next = Number(chosen) || 1;
    const r = await dialog({
      title: '実施した日の確認',
      message: `同じ人の、別の車両の乗務前点呼（${hm(first)}）があります。\n${time} は、どちらの日に実施した点呼ですか？`,
      buttons: [['', '入力し直す', 'btn-secondary'],
        ['0', `当日（${mdLabel(ymd)}）`, 'btn-secondary'],
        [String(next), `${dayName(next)}（${mdLabel(shiftYmd(ymd, next))}）`, 'btn-primary']]
    });
    return r.value || null;
  }

  /** 前の点呼より早い時刻なら、翌日かどうかを確認してから保存する */
  async function commitTime(inp, ymd, rid, p) {
    const entry = findEntry(ymd, rid);
    if (!entry || !CAN_EDIT) return;
    const old = val(entry, p + 'Time');
    if (inp.validity.badInput) {
      inp.value = old;
      await dialog({ title: '点呼時間', message: '時刻が途中までしか入力されていないため、元に戻しました。', buttons: [['', 'OK', 'btn-primary']] });
      return;
    }
    const time = inp.value;
    if (time === old) { syncRows(); return; }
    if (!time) { await saveTime(ymd, rid, p, { [p + 'Time']: '', [p + 'Day']: '' }); return; }
    if (p === 'g1') {
      const day = await askStartDay(ymd, entry, time);
      if (day === null) { inp.value = old; inp.focus(); return; }
      await saveTime(ymd, rid, p, { g1Time: time, g1Day: day });
      return;
    }

    const before = PFXS.slice(0, PFXS.indexOf(p)).map(q => pointMinutes(entry, q)).filter(x => x !== null);
    const prev = before.length ? Math.max(...before) : 0;
    const prevDay = Math.floor(prev / 1440);
    let day = autoDay(prev, time);
    const chosen = val(entry, p + 'Day');
    if (chosen !== '' && Number(chosen) > day) {
      // 直す前の「翌日」を黙って引き継ぐと、当日の点呼が24時間以上後の記録になる
      const r = await dialog({
        title: '実施した日の確認',
        message: `直す前は「${dayName(Number(chosen))}」の点呼でした。\n${time} は、どちらの日に実施した点呼ですか？`,
        buttons: [['', '時刻を元に戻す', 'btn-secondary'],
          [chosen, `${dayName(Number(chosen))}（${mdLabel(shiftYmd(ymd, Number(chosen)))}）`, 'btn-secondary'],
          [String(day), `${dayName(day)}（${mdLabel(shiftYmd(ymd, day))}）`, 'btn-primary']]
      });
      if (!r.value) { inp.value = old; inp.focus(); return; }
      day = Number(r.value);
    } else if (day > prevDay && chosen !== String(day)) {
      const r = await dialog({
        title: '実施した日の確認',
        message: `前の点呼（${hm(prev)}）より早い時刻です。\n${dayName(day)}（${mdLabel(shiftYmd(ymd, day))}）の ${time} に実施した点呼ですか？`,
        buttons: [['', 'いいえ（入力し直す）', 'btn-secondary'], ['ok', `はい、${dayName(day)}です`, 'btn-primary']]
      });
      if (!r.value) { inp.value = old; inp.focus(); return; }
    }
    await saveTime(ymd, rid, p, { [p + 'Time']: time, [p + 'Day']: String(Math.min(day, MAX_DAY)) });
  }

  // ── 行・1日単位の操作（保存待ちがあるときは、先に保存を終える） ──
  function whenSaved() {
    if (!saver.queue.length && !saver.busy) return true;
    notice('保存が終わっていない入力があります。保存が終わってから、もう一度操作してください。');
    return false;
  }

  /** 1日分を変更する操作。理由が必要と返されたら入力してもらう */
  async function runDayAction(ymd, action, params, title) {
    if (!whenSaved()) return false;
    notice('');
    const send = Object.assign({ ymd }, params);
    for (;;) {
      try {
        const day = await ajax(action, send);
        const local = getOrCreateDay(ymd);
        local.entries = local.entries.filter(e => !e._local);
        applyServerDay(ymd, day);
        refreshCheck();
        return true;
      } catch (e) {
        if (e.code !== 'reason_required') { notice(`${title}できませんでした。${e.message}`); return false; }
        const reason = await askReason(title, params.message || e.message);
        if (!reason) return false;
        send.reason = reason;
      }
    }
  }

  async function removeEntry(ymd, rid) {
    const day = getOrCreateDay(ymd);
    const e = findEntry(ymd, rid);
    if (!e) return;
    if (e._local && !saver.queue.some(q => q.rid === rid)) {
      day.entries = day.entries.filter(x => x !== e);
      syncRows();
      return;
    }
    await runDayAction(ymd, 'tenrec_daily_delete_row', { rid }, '行を削除');
  }

  async function clearDay(ymd) {
    const own = isSheetKey(staffKey(ymd, getOrCreateDay(ymd), currentSheet));
    const target = `「${currentSheet.name}」の行${own ? 'と点呼執行者' : ''}`;
    await runDayAction(ymd, 'tenrec_daily_clear', { aff: D.aff, message: `${formatDateJa(ymd)} の${target}をすべて消します。訂正履歴から元に戻せます。` }, 'クリア');
  }

  async function copyFromYesterday(ymd) {
    await runDayAction(ymd, 'tenrec_daily_copy_prev', { aff: D.aff }, '前日コピー');
  }

  // ── 確認が必要な記録 ──
  let checkSeq = 0;
  async function refreshCheck() {
    refreshDone();
    const box = document.getElementById('daily-check');
    if (!box) return;
    const ymd = currentDate, seq = ++checkSeq;
    let frames;
    try {
      frames = await ajax('tenrec_daily_check', { ymd });
    } catch (e) {
      if (seq === checkSeq) box.innerHTML = '<div class="check-panel is-ng">記録の確認ができませんでした。「最新を表示」を押してください。</div>';
      return;
    }
    if (seq !== checkSeq || ymd !== currentDate) return;

    const visible = displayRows(ymd);
    const items = [];
    let shown = 0;
    frames.forEach(f => {
      if (!f.rids.some(r => visible.some(e => e.rid === r))) return;
      shown++;
      f.issues.forEach(x => {
        const nos = x.rows.map(no => visible.findIndex(e => e.rid === f.rids[f.rows.indexOf(no)]) + 1).filter(Boolean);
        // 当日の乗務後点呼がまだなのは通常の状態なので、色を弱める
        const waiting = x.code === 'ROL002' && ymd >= (D.today || '');
        items.push(`<li class="is-${waiting ? 'waiting' : esc(x.level)}"><b>${esc(f.driver || '運転者なし')}</b>${nos.length ? `（${nos.join('・')}行目）` : ''} ${esc(waiting ? '乗務後点呼の入力待ちです。' : x.message)}</li>`);
      });
    });
    if (!shown) { box.innerHTML = ''; return; }
    box.innerHTML = items.length
      ? `<div class="check-panel is-ng"><strong>確認が必要な記録（${items.length}件）</strong><ul>${items.join('')}</ul></div>`
      : `<div class="check-panel is-ok">✓ ${shown}人分の点呼に、確認が必要な点はありません。</div>`;
  }

  // ── 入力完了（点呼がない人を、休みと確認する） ──
  let doneSeq = 0;
  async function refreshDone() {
    const box = document.getElementById('daily-done');
    if (!box || !currentSheet || currentSheet.closed) return;
    const ymd = currentDate, seq = ++doneSeq;
    let s;
    try {
      s = await ajax('tenrec_daily_done_state', { ymd, aff: D.aff });
    } catch (e) {
      if (seq === doneSeq) box.innerHTML = '<div class="check-panel is-ng">入力完了の状態を確認できませんでした。「最新を表示」を押してください。</div>';
      return;
    }
    if (seq !== doneSeq || ymd !== currentDate) return;
    const missing = s.absent.filter(x => !x.confirmed);
    const button = (done, label) => CAN_EDIT && s.past ? ` <button type="button" class="btn btn-${done ? 'primary' : 'secondary'} btn-sm" data-done="${done ? 1 : 0}">${label}</button>` : '';
    if (!s.past) box.innerHTML = '';
    else if (!s.done) box.innerHTML = `<div class="check-panel is-ng">この日の点呼は、まだ「入力完了」になっていません。${button(true, '入力を完了にする')}</div>`;
    else if (missing.length) box.innerHTML = `<div class="check-panel is-ng">入力完了の後で、点呼がなく、休みとも確認していない人が出ました：<b>${missing.map(x => esc(x.name)).join('、')}</b>${button(true, 'もう一度確認する')}${button(false, '入力完了を取り消す')}</div>`;
    else box.innerHTML = `<div class="check-panel is-ok">✓ 入力完了（${esc(s.done.at.slice(0, 16))} ${esc(s.done.by)}）。点呼がない ${s.absent.length}人は、勤務していないと確認済みです。${button(false, '取り消す')}</div>`;
    box.querySelectorAll('[data-done]').forEach(b => b.addEventListener('click', () => setDone(ymd, b.dataset.done === '1')));
  }

  async function setDone(ymd, on) {
    if (!whenSaved()) return;
    notice('');
    try {
      const send = { ymd, aff: D.aff, done: on ? '1' : '0' };
      if (on) {
        const s = await ajax('tenrec_daily_done_state', { ymd, aff: D.aff });
        const names = list => list.map(x => `・${x.name}`).join('\n');
        const shown = s.absent.filter(x => !x.hidden), hidden = s.absent.filter(x => x.hidden);
        const r = await dialog({
          title: `${formatDateJa(ymd)}（${currentSheet.name}）の入力を完了にします`,
          message: (s.absent.length ? `次の ${s.absent.length}人は、点呼がありません。全員、この日は勤務していませんか？\n（登録すると、勤怠管理のV7で「勤務なし」と確定します）` : 'この所属の全員に点呼があります。')
            + (shown.length ? '\n\n' + names(shown) : '')
            + (hidden.length ? `\n\n【一覧に出していない人】\n${names(hidden)}` : '')
            + (s.unresolved ? `\n\n※運転者が決まらない点呼が ${s.unresolved}件あります。上の人の点呼でないか、先に確かめてください。` : ''),
          buttons: [['', '戻って直す', 'btn-secondary'], ['ok', s.absent.length ? '全員勤務なし。完了にする' : '完了にする', 'btn-primary']]
        });
        if (!r.value) return;
        send.absent = s.absent.map(x => x.id);
      }
      await ajax('tenrec_daily_set_done', send);
    } catch (e) { notice(`${on ? '入力完了に' : '取り消し'}できませんでした。${e.message}`); }
    await refreshDay(ymd);
    if (ymd === currentDate) refreshDone();
  }

  // ── 訂正履歴 ──
  const ACTION_LABELS = { row_add: '行を追加', row_update: '変更', row_delete: '行を削除', day_clear: 'クリア', day_copy: '前日コピー', day_import: 'Excel取込', row_import: 'Excelで上書き', staff_update: '執行者を変更', restore: '復元', day_done: '入力完了', day_undone: '入力完了を取消' };

  function historyDetail(h) {
    if (h.action === 'row_add' || h.action === 'row_update' || h.action === 'row_import' || h.action === 'staff_update') {
      return Object.keys(h.before || {}).filter(f => f !== 'empId' && !/Kakunin$/.test(f))
        .map(f => `${esc(fieldLabel(f))}：${esc(fieldText(f, h.before[f]))} → <b>${esc(fieldText(f, h.after[f]))}</b>`).join('<br>');
    }
    if (h.action === 'day_done') {
      const ids = (h.after && h.after.absent) || [];
      return ids.length ? `点呼なしを確認（${ids.length}人）：` + ids.map(id => esc((employees.find(x => x.id === Number(id)) || { name: '社員ID ' + id }).name)).join('、') : '点呼がない人はいません';
    }
    if (h.action === 'day_undone') return '';
    const src = h.action === 'row_delete' || h.action === 'day_clear' ? h.before : h.after;
    const rows = ((src && src.entries) || []).filter(e => !isBlank(e));
    const names = rows.map(e => esc(e.driver || e.car || '運転者なし'));
    const filled = Object.values((h.after && h.after.filled) || {});
    return `${rows.length}行${names.length ? '：' + names.join('、') : ''}`
      + (filled.length ? `<br>空欄を補完：${filled.map(x => `${esc(x.driver)}（${Object.keys(x.values).filter(f => f !== 'empId' && !/Kakunin$/.test(f)).map(f => esc(fieldLabel(f))).join('、')}）`).join('、')}` : '');
  }

  async function openHistory(ymd) {
    let list;
    try { list = await ajax('tenrec_daily_history', { ymd }); } catch (e) { notice('訂正履歴を読み込めませんでした。' + e.message); return; }
    const entries = getOrCreateDay(ymd).entries;
    if (currentSheet) {
      // ほかの所属だけの操作は出さない。所属が分からないもの（執行者の変更・v2.12.0 以前の操作）は、拠点で見分ける
      list = list.filter(h => {
        const e = h.rid && entries.find(x => x.rid === h.rid);
        const a = Object.assign({}, h.after), b = Object.assign({}, h.before), old = [...(a.entries || []), ...(b.entries || [])]; // 空の内容は [] で届く
        const ids = [a.affId, b.affId, e && sheetOf(e), ...old.map(sheetOf)].filter(Boolean).map(String);
        if (ids.length) return ids.includes(currentSheet.id);
        const keys = [a.base, b.base, e && e.base, ...old.map(x => x.base)].filter(Boolean);
        return !keys.length || keys.includes(currentBase) || keys.includes('a' + currentSheet.id);
      });
    }
    const bg = document.createElement('div');
    bg.className = 'modal-bg open';
    bg.innerHTML = `<div class="modal modal-wide" role="dialog" aria-modal="true"><h3>🕘 訂正履歴　${formatDateJa(ymd)}</h3>
      <div class="tbl-wrap history-wrap"><table><thead><tr><th>日時</th><th>変更した人</th><th>操作</th><th>運転者</th><th>内容</th><th>理由</th><th></th></tr></thead><tbody>
      ${list.length ? list.map(h => {
        const e = h.rid && entries.find(x => x.rid === h.rid);
        const canRestore = CAN_EDIT && (h.action === 'row_delete' || h.action === 'day_clear');
        return `<tr><td class="td-mono nowrap">${esc(h.at.slice(0, 16))}</td><td class="nowrap">${esc(h.user)}</td><td class="nowrap">${esc(ACTION_LABELS[h.action] || h.action)}</td>
          <td class="nowrap">${esc((e && e.driver) || '')}</td><td>${historyDetail(h)}</td><td>${esc(h.reason)}</td>
          <td>${canRestore ? `<button type="button" class="btn btn-secondary btn-sm" data-restore="${h.id}">復元</button>` : ''}</td></tr>`;
      }).join('') : '<tr><td colspan="7" class="td-empty">履歴はありません</td></tr>'}
      </tbody></table></div>
      <div class="modal-actions"><button type="button" class="btn btn-secondary" data-close>閉じる</button></div></div>`;
    bg.addEventListener('click', async ev => {
      if (ev.target.dataset.close !== undefined || ev.target === bg) bg.remove();
      if (ev.target.dataset.restore) {
        bg.remove();
        await runDayAction(ymd, 'tenrec_daily_restore', { id: ev.target.dataset.restore }, '復元');
      }
    });
    bg.addEventListener('keydown', ev => { if (ev.key === 'Escape') bg.remove(); });
    document.querySelector('.tenrec-wrap').appendChild(bg);
    bg.querySelector('[data-close]').focus();
  }

  // ── Excel 取込 ──
  let importDays = [];

  function resetImport(open) {
    importDays = [];
    document.getElementById('import-panel').hidden = !open;
    document.getElementById('import-file').value = '';
    document.getElementById('import-result').innerHTML = '';
  }

  function importParams() {
    return {
      aff: D.aff, file: document.getElementById('import-file').files[0],
      untimed: document.getElementById('import-untimed').checked ? '1' : '0'
    };
  }

  async function previewImport() {
    const params = importParams();
    if (!params.file || !whenSaved()) return;
    const box = document.getElementById('import-result');
    box.innerHTML = '';
    showLoading(true);
    try {
      importDays = await ajax('tenrec_import_preview', params);
      renderImportPreview();
    } catch (e) {
      box.innerHTML = `<div class="alert alert-warn">読み取れませんでした。${esc(e.message)}</div>`;
    }
    showLoading(false);
  }

  function renderImportPreview() {
    const fold = (title, lines, cls) => lines.length ? `<details class="${cls || ''}"><summary>${title}</summary>${lines.map(esc).join('<br>')}</details>` : '';
    const overLine = (i, x) => `<label class="import-over"><input type="checkbox" data-import-over="${i}" value="${esc(x.sig)}" ${x.edited ? 'data-edited' : ''}>
      <span>${esc(x.driver)}${x.edited ? ' <span class="badge badge-red">画面で直した値</span>' : ''}：${x.items.filter(v => !/Kakunin$/.test(v.field) || x.items.length === 1).map(v => `${esc(fieldLabel(v.field))}「${esc(fieldText(v.field, v.now))}」→<b>「${esc(fieldText(v.field, v.excel))}」</b>`).join('、')}</span></label>`;
    const rows = importDays.map((d, i) => {
      const n = d.added.length + d.filled.length;
      const future = d.ymd > D.today;
      return `<tr>
        <td><input type="checkbox" data-import-day="${i}" aria-label="${esc(formatDateJa(d.ymd))}を取り込む" ${n && !future ? 'checked' : ''} ${n || d.over.length ? '' : 'disabled'}></td>
        <td class="nowrap">${esc(formatDateJa(d.ymd))}${future && n ? '<br><span class="badge badge-red">未来の日付</span>' : ''}</td>
        <td class="import-detail">
          ${fold(`追加する行：${d.added.length}行`, d.added)}
          ${fold(`空欄を補う行：${d.filled.length}行`, d.filled.map(f => `${f.driver}：` + Object.entries(f.values).filter(([k]) => k !== 'empId' && !/Kakunin$/.test(k)).map(([k, v]) => `${fieldLabel(k)}＝${fieldText(k, v)}`).join('、')))}
          ${d.same ? `<div>登録済みと同じ：${Number(d.same)}行</div>` : ''}
          ${fold(`点呼時間がないため除外：${d.skipped.length}行`, d.skipped)}
        </td>
        <td class="import-detail">
          ${d.over.length ? `<details class="is-warn" open><summary>登録済みと違う値：${d.over.length}件（チェックしたものだけ、Excelの値で上書きします）</summary>${d.over.map(x => overLine(i, x)).join('')}</details>` : ''}
          ${fold(`Excelにない登録済みの行：${d.extra.length}行（消しません。不要なら画面で削除してください）`, d.extra, 'is-warn')}
          ${fold(`そのほかの違い：${d.diffs.length}件（登録済みを残します。必要なら画面で直してください）`, d.diffs.map(x => `${x.driver}：${fieldLabel(x.field)}　登録済み「${fieldText(x.field, x.now)}」／Excel「${fieldText(x.field, x.excel)}」`), 'is-warn')}
          ${d.warnings.map(w => `<div class="is-warn">⚠ ${esc(w)}</div>`).join('')}
        </td></tr>`;
    });
    const over = importDays.flatMap(d => d.over), free = over.filter(x => !x.edited).length;
    document.getElementById('import-result').innerHTML = (over.length ? `<div class="import-option"><button type="button" class="btn btn-secondary btn-sm" id="btn-over-all" ${free ? '' : 'disabled'}>登録済みと違う値を、まとめて選ぶ（${free}件）</button>
      <button type="button" class="btn btn-secondary btn-sm" id="btn-over-none">選ばない</button>${over.length > free ? `<span>「画面で直した値」${over.length - free}件は、まとめて選べません。1件ずつ確認してください。</span>` : ''}</div>` : '')
      + `<div class="tbl-wrap"><table><thead><tr>
      <th><input type="checkbox" id="import-all" aria-label="すべて選択"></th><th>日付</th><th>取り込む内容</th><th>確認してください</th></tr></thead><tbody>${rows.join('')}</tbody></table></div>
      <div class="form-actions import-option"><button type="button" class="btn btn-primary" id="btn-import-run"></button></div>`;
    updateImportButton();
  }

  function pickedImportDays() {
    return [...document.querySelectorAll('[data-import-day]:checked')].map(el => importDays[el.dataset.importDay].ymd);
  }
  /** 取り込む日のうち、上書きに選んだもの [ 日付 => 印の一覧 ] */
  function pickedOverwrites() {
    const out = {};
    document.querySelectorAll('[data-import-over]:checked').forEach(el => {
      if (!document.querySelector(`[data-import-day="${el.dataset.importOver}"]`).checked) return;
      const ymd = importDays[el.dataset.importOver].ymd;
      (out[ymd] = out[ymd] || []).push(el.value);
    });
    return out;
  }
  /** 上書きを選んだ日は、取り込む日にする。上書きしかない日は、選ばなくなったら外す */
  function syncImportDay(i) {
    const day = document.querySelector(`[data-import-day="${i}"]`), d = importDays[i];
    if (document.querySelector(`[data-import-over="${i}"]:checked`)) day.checked = true;
    else if (!d.added.length && !d.filled.length) day.checked = false;
  }
  function updateImportButton() {
    const btn = document.getElementById('btn-import-run');
    if (!btn) return;
    const n = pickedImportDays().length;
    const m = Object.values(pickedOverwrites()).flat().length;
    btn.textContent = `💾 選んだ${n}日分を「${currentSheet.name}」に登録${m ? `（${m}件を上書き）` : ''}`;
    btn.disabled = !n;
  }

  async function runImport() {
    const days = pickedImportDays();
    if (!days.length || !whenSaved()) return;
    const over = pickedOverwrites(), m = Object.values(over).flat().length;
    const r = await dialog({
      title: 'Excel取込', message: `${days.length}日分を「${currentSheet.name}」の記録として登録します。` + (m ? `\n\n登録済みの ${m}件を、Excelの値で上書きします。前の値は「訂正履歴」に残ります。` : ''),
      buttons: [['', 'キャンセル', 'btn-secondary'], ['ok', '登録', 'btn-primary']]
    });
    if (!r.value) return;
    showLoading(true);
    let html;
    try {
      const res = await ajax('tenrec_import_run', Object.assign(importParams(), { days, over }));
      html = (res.saved.length ? `<div class="alert alert-success">✅ ${res.saved.length}日分を登録しました。</div>` : '')
        + (res.failed.length ? `<div class="alert alert-warn">登録できなかった日があります。<br>${res.failed.map(f => esc(`${formatDateJa(f.ymd)}：${f.message}`)).join('<br>')}</div>` : '');
      for (const ym of new Set(res.saved.map(d => d.slice(0, 6)))) await loadMonthData(ym);
      if (res.saved.length) await showDay(res.saved.includes(currentDate) ? currentDate : res.saved[0]);
      resetImport(true);
    } catch (e) {
      html = `<div class="alert alert-warn">登録の途中で失敗しました。もう一度ファイルを選び、残りを確認してください。${esc(e.message)}</div>`;
    }
    document.getElementById('import-result').innerHTML = html;
    showLoading(false);
  }

  function initImport() {
    const panel = document.getElementById('import-panel');
    if (!panel) return;
    document.getElementById('btn-import-open').addEventListener('click', () => resetImport(true));
    document.getElementById('btn-import-close').addEventListener('click', () => resetImport(false));
    const file = document.getElementById('import-file');
    file.addEventListener('click', () => { file.value = ''; }); // 直した同じファイルを選び直せるように
    file.addEventListener('change', previewImport);
    document.getElementById('import-untimed').addEventListener('change', previewImport);
    document.getElementById('import-result').addEventListener('change', ev => {
      if (ev.target.id === 'import-all') panel.querySelectorAll('[data-import-day]:not(:disabled)').forEach(el => { el.checked = ev.target.checked; });
      if (ev.target.dataset.importOver) syncImportDay(ev.target.dataset.importOver);
      updateImportButton();
    });
    document.getElementById('import-result').addEventListener('click', ev => {
      if (ev.target.id === 'btn-import-run') runImport();
      if (ev.target.id === 'btn-over-all' || ev.target.id === 'btn-over-none') {
        const on = ev.target.id === 'btn-over-all';
        panel.querySelectorAll('[data-import-over]').forEach(el => { el.checked = on && el.dataset.edited === undefined; });
        importDays.forEach((d, i) => { if (d.over.length) syncImportDay(i); });
        updateImportButton();
      }
    });
  }

  // ── 執行者の自動補完 ──
  /**
   * 稼働日 ymd の day 日後・timeStr の執行者を選ぶ。
   * マスタの 24:00～47:59 は、その曜日の翌日の 0:00～23:59。翌日以降の点呼は、稼働日の曜日の 24時以降の行を先に探し、
   * なければ実際の曜日の行を探す。所属を決めた行、拠点を決めた行、全拠点の行の順に、また曜日を決めた行を「月～土」「全日」より優先する。
   */
  function resolveExec(ymd, day, timeStr) {
    const toMin = t => { if (!t) return null; const [h, m] = t.split(':').map(Number); return h * 60 + m; };
    const tMin = toMin(timeStr);
    const rank = e => (/^a\d+$/.test(e.base) ? 4 : e.base ? 2 : 0) + (e.day === '月～土' || e.day === '全日' ? 0 : 1);
    const matches = (e, back) => { // back 日前の曜日の行として調べる
      const week = ymdToDate(shiftYmd(ymd, day - back)).getDay();
      if (e.day === '月～土' ? week === 0 : e.day !== '全日' && e.day !== '日月火水木金土'[week] + '曜日') return false;
      if (!e.start || !e.end || tMin === null) return back === 0;
      const t = tMin + back * 1440, s = toMin(e.start), n = toMin(e.end);
      if (back && n < 1440) return false;
      return n >= s ? t >= s && t <= n : t >= s || t <= n; // 終了が前なら日をまたぐ時間帯（以前の登録）
    };
    for (let r = 5; r >= 0; r--) {
      const list = execMaster.filter(e => rank(e) === r);
      for (let back = day; back >= 0; back--) {
        const hit = list.find(e => matches(e, back));
        if (hit) return hit.name;
      }
    }
    return '';
  }

  function autoFillExecs(ymd) {
    getOrCreateDay(ymd).entries.filter(isVisible).forEach(e => {
      const values = {};
      PFXS.forEach(p => {
        if (val(e, p + 'Exec') || !val(e, p + 'Time')) return;
        const exec = resolveExec(ymd, Number(val(e, p + 'Day')) || 0, e[p + 'Time']);
        if (exec) values[p + 'Exec'] = exec;
      });
      if (Object.keys(values).length) updateEntry(ymd, e.rid, values);
    });
  }

  // ── 月・日の移動 ──
  async function showDay(ymd) {
    await ensureMonthLoaded(ymd.slice(0, 6));
    renderDailyView(ymd);
    document.getElementById('day-select').value = dayInputValue(ymd);
    // 月の一括取得から時間がたっていることがあるため、表示する日は読み直す（表示する社員の選択もここで読む）
    await refreshDay(ymd, true);
  }
  function dayInputValue(ymd) {
    return ymd.slice(0, 4) + '-' + ymd.slice(4, 6) + '-' + ymd.slice(6, 8);
  }
  /** 日付の欄。カレンダーで選んだときはすぐに、キーボードで打つ間は待ち、Enter か欄を離れたときに移動する */
  function initDaySelect() {
    const inp = document.getElementById('day-select');
    let typing = false;
    const go = () => {
      typing = false;
      const ymd = inp.value.replace(/-/g, '');
      if (!ymd || !inp.validity.valid) inp.value = dayInputValue(currentDate); // 途中までの日付では移動しない
      else if (ymd !== currentDate) showDay(ymd);
    };
    inp.addEventListener('keydown', ev => { if (ev.key === 'Enter') go(); else if (ev.key !== 'Tab') typing = true; });
    inp.addEventListener('pointerdown', () => { typing = false; });
    inp.addEventListener('change', () => { if (!typing) go(); });
    inp.addEventListener('blur', go);
  }

  function moveDay(diff) {
    return showDay(shiftYmd(currentDate, diff));
  }

  // ============================================================
  // 印刷・PDF出力（別ウィンドウ）
  // ============================================================
  function execSummary(day) {
    day = day || {};
    return `統括: ${day.supervisor || '　'} / 運行管理者: ${day.manager || '　'} ${day.manager2 || '　'} / 補助者: ${day.helper || '　'} ${day.helper2 || '　'}`;
  }

  /** 点呼執行者の表示。全所属のときは、記録のある拠点・所属ごとに1つ */
  function staffLines(ymd, day, sheet) {
    if (sheet) return [execSummary(staffOf(day, staffKey(ymd, day, sheet)))];
    const own = Object.keys((day && day.staff) || {}).filter(b => Object.values(staffOf(day, b)).some(Boolean));
    const common = Object.values(staffOf(day, '')).some(Boolean);
    return [...(common || !own.length ? [execSummary(day)] : []), ...own.map(b => `【${isSheetKey(b) ? affName(b.slice(1)) : b}】${execSummary(staffOf(day, b))}`)];
  }

  /** 印刷する点呼時間。稼働日と違う日に実施したものは、必ず月日を付ける */
  function printTime(e, p, workYmd) {
    const time = val(e, p + 'Time');
    const n = Number(val(e, p + 'Day')) || 0;
    return time && n ? `${mdLabel(shiftYmd(workYmd, n))}<br>${esc(time)}` : esc(time);
  }

  /**
   * 1ページ分の行を作る。
   * mode 'start'：始業日の表に、翌日以降の点呼も載せる
   * mode 'actual'：点呼を実施した日の表に載せる（翌日の乗務後点呼は、翌日のページに出る）
   */
  function printRows(ymd, mode, sheet) {
    const rows = [];
    const pick = (workYmd, show) => {
      const day = dailyData[workYmd];
      sortRows(((day && day.entries) || []).filter(e => !e._local), naturalOrder).forEach(e => {
        if (sheet && sheetOf(e) !== sheet.id) return;
        if (!(e.car || e.driver || e.dest || PFXS.some(p => e[p + 'Time']))) return;
        const points = PFXS.map(p => show(Number(val(e, p + 'Day')) || 0, p, e));
        if (workYmd !== ymd && !points.some(Boolean)) return;
        // 実施日の表では、翌日に乗り換えた車両の行は、翌日の表だけに出す
        if (mode === 'actual' && workYmd === ymd && Number(val(e, 'g1Day')) > 0) return;
        rows.push({ e, workYmd, points });
      });
    };
    if (mode === 'actual') {
      for (let n = MAX_DAY; n > 0; n--) pick(shiftYmd(ymd, -n), (d, p, e) => d === n && !!val(e, p + 'Time'));
      pick(ymd, d => d === 0);
    } else {
      pick(ymd, () => true);
    }
    return rows;
  }

  const NOTE3 = {
    start: '記録は、乗務前点呼を実施した日の表に記載する。翌日以降に実施した点呼は、点呼時間に実施した月日を付けて示す。',
    actual: '記録は 00:00～24:00 の間に実施した各点呼の実施状況を記載すること。',
  };

  function printOptions() {
    const mode = document.getElementById('print-mode').value;
    try { localStorage.setItem('tenrec_print_mode', mode); } catch (e) { /* 保存できなくても印刷はできる */ }
    return { mode, sheet: currentSheet };
  }

  /** 印刷してよい状態か。未保存や所属未設定の行があれば知らせる */
  async function readyToPrint(ymds, sheet) {
    if (saver.queue.length) { alert('保存が終わっていない入力があります。保存してから印刷してください。'); return false; }
    if (!sheet) return true;
    const n = ymds.reduce((t, d) => t + ((dailyData[d] && dailyData[d].entries) || []).filter(e => !e._local && !sheetOf(e) && inSheet(e) && !isBlank(e)).length, 0);
    if (!n) return true;
    const r = await dialog({
      title: 'どの所属の表か決まっていない行があります',
      message: `どの所属の表か決まっていない行が ${n} 件あり、「${sheet.name}」の印刷には載りません。「所属の表」の列で選ぶか、「全所属をまとめて見る」から印刷してください。`,
      buttons: [['', '戻る', 'btn-secondary'], ['ok', 'このまま印刷', 'btn-primary']]
    });
    return !!r.value;
  }

  function openPrintWin(docTitle, pages, mode) {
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

      if (!page.rows.length) {
        bodyHTML += `<tr><td colspan="47" style="text-align:center;color:#aaa;padding:4px;">記録なし</td></tr>`;
      } else {
        page.rows.forEach(({ e, workYmd, points }, i) => {
          const carried = workYmd !== page.ymd;
          bodyHTML += `<tr><td>${i + 1}</td><td>${esc(e.car)}</td><td>${esc(e.driver)}${carried ? `<br>（${mdLabel(workYmd)}始業）` : ''}</td><td>${esc(e.dest)}</td>`;
          PFXS.forEach((p, k) => {
            if (!points[k]) { bodyHTML += '<td></td><td></td><td></td><td></td><td></td><td></td>'; return; }
            bodyHTML += `<td>${esc(e[p + 'Method'])}</td><td>${esc(e[p + 'Alco'])}</td><td>${esc(e[p + 'AlcoVal'])}</td><td>${esc(e[p + 'Kakunin'])}</td><td>${mode === 'actual' ? esc(e[p + 'Time']) : printTime(e, p, workYmd)}</td><td>${esc(e[p + 'Exec'])}</td>`;
          });
          bodyHTML += `<td>${carried ? '' : esc(e.note)}</td></tr>`;
        });
      }
      bodyHTML += '</tbody></table>';
      bodyHTML += `<div class="footer-note">注1：確認事項は、①酒気帯びの有無　②運転者の疾病、疲労等の状況、睡眠不足の状況　③日常点検の状況　④その他必要な事項（携帯用アルコール検知器、免許証、検査証、運行指示書、乗務記録、チャート紙等の携行状況等）　⑤自動車、道路及び運行の状況　⑥交替運転者に対する通告　⑦その他必要な事項（事故・違反・乗客の異常。遺失物等の有無及び乗務記録・チャート紙等の記載状況等）とする。<br>注2：点呼方法欄中、[対面]とは対面による点呼方法を示し、[電話]とは電話等での間接的な点呼方法を示す。<br>注3：${NOTE3[mode]}</div>`;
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

  /** 実施日の表に載せる場合に必要な、前の月の末尾も読み込む */
  async function loadForPrint(ymStr, mode) {
    if (!await ensureMonthLoaded(ymStr)) return false;
    return mode !== 'actual' || ensureMonthLoaded(shiftYmd(ymStr + '01', -1).slice(0, 6));
  }

  async function printDaily() {
    const ymd = currentDate;
    const { mode, sheet } = printOptions();
    if (!await readyToPrint([ymd], sheet) || !await loadForPrint(ymd.slice(0, 6), mode)) return;
    const titleStr = `${ymd.slice(0, 4)}-${ymd.slice(4, 6)}-${ymd.slice(6, 8)}　${formatDateJa(ymd)}${sheet ? '　' + sheet.label : ''}`;
    openPrintWin('日次点呼記録　' + titleStr, [{
      title: titleStr, execStr: staffLines(ymd, dailyData[ymd], sheet).join('　'), rows: printRows(ymd, mode, sheet), ymd
    }], mode);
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
    const { mode, sheet } = printOptions();
    if (saver.queue.length) { alert('保存が終わっていない入力があります。保存してから印刷してください。'); return; }
    // ほかの人の入力も含めて印刷するため、読み直す
    showLoading(true);
    const loaded = await loadMonthData(ymStr) && await loadForPrint(ymStr, mode);
    showLoading(false);
    if (!loaded) return;
    syncRows();
    const ymds = Array.from({ length: getDaysInMonth(y, m) }, (_, i) => ymStr + String(i + 1).padStart(2, '0'));
    if (!await readyToPrint(ymds, sheet)) return;

    const pages = [];
    for (let d = 1; d <= getDaysInMonth(y, m); d++) {
      const ymd = ymStr + String(d).padStart(2, '0');
      const day = dailyData[ymd];
      const rows = printRows(ymd, mode, sheet);
      if (scope === 'all' && !rows.length) continue;
      const titleStr = `${warekiYear(y)}${m}月${d}日（${WEEKDAY_JA[ymdToDate(ymd).getDay()]}）${sheet ? '　' + sheet.label : ''}`;
      pages.push({ title: titleStr, execStr: staffLines(ymd, day, sheet).join('　'), rows, ymd });
    }
    if (!pages.length) { alert(`${y}年${m}月にデータがありません。`); return; }
    openPrintWin(`月次点呼記録　${y}年${m}月`, pages, mode);
  }

  async function initDailyPage() {
    initDaySelect();
    document.getElementById('btn-prev-day').addEventListener('click', () => moveDay(-1));
    document.getElementById('btn-next-day').addEventListener('click', () => moveDay(1));
    document.getElementById('btn-print-daily').addEventListener('click', printDaily);
    document.getElementById('btn-print-month-open').addEventListener('click', showPrintMonthModal);
    document.getElementById('btn-print-month-cancel').addEventListener('click', closePrintMonthModal);
    document.getElementById('btn-print-month').addEventListener('click', printMonth);
    document.getElementById('save-status').addEventListener('click', onStatusClick);
    initImport();
    try {
      const mode = localStorage.getItem('tenrec_print_mode');
      if (NOTE3[mode]) document.getElementById('print-mode').value = mode;
    } catch (e) { /* 初期値のまま */ }
    const viewSel = document.getElementById('view-select');
    viewSel.addEventListener('change', function () { currentView = this.value; notice(''); rowOrder.clear(); syncRows(); refreshCheck(); });
    const affSel = document.getElementById('aff-select');
    affSel.addEventListener('change', function () {
      currentAff = this.value;
      try { localStorage.setItem('tenrec_aff', currentAff); } catch (e) { /* 今回だけ有効 */ }
      notice(''); rowOrder.clear(); syncRows(); refreshCheck();
    });
    window.addEventListener('beforeunload', ev => {
      const a = document.activeElement;
      const typing = CAN_EDIT && a && a.matches('#entry-tbody input') && a.value !== a.defaultValue;
      if (saver.queue.length || typing) { ev.preventDefault(); ev.returnValue = ''; }
    });
    // ほかの人の入力を取り込む（1分ごと。保存待ちや確認画面があるときは行わない）
    setInterval(() => {
      if (!document.hidden && !saver.queue.length && !document.querySelector('.modal-bg.open')) refreshDay(currentDate).then(refreshCheck);
    }, 60000);

    showLoading(true);
    try {
      let list;
      [execMaster, vehicleMaster, list, roster] = await Promise.all([
        ajax('tenrec_exec_get_list'),
        ajax('tenrec_vehicle_get_list'),
        ajax('tenrec_employee_get_list'),
        ajax('tenrec_roster_get'),
      ]);
      setEmployees(list);
      execMaster = execMaster.filter(e => !currentSheet || !e.base || e.base === currentBase || e.base === 'a' + currentSheet.id);
      if (!await loadMonthData(currentDate.slice(0, 6))) throw new Error('month');
    } catch (e) {
      // 記録を読めていない状態で入力させない
      document.getElementById('daily-content').innerHTML = '<div class="alert alert-warn">データの読み込みに失敗しました。ページを再読み込みしてください。</div>';
      return;
    } finally {
      showLoading(false);
    }

    affSel.innerHTML = choiceOptions([['', '全所属'], ...[...affById.values()].map(a => [a.id, a.name])], '');
    try {
      const savedAff = localStorage.getItem('tenrec_aff') || '';
      if (!currentSheet && affById.has(savedAff)) { currentAff = savedAff; affSel.value = savedAff; }
    } catch (e) { /* 初期値のまま */ }
    document.querySelectorAll('[data-roster-only]').forEach(el => { el.style.display = employees.length ? '' : 'none'; });
    await showDay(currentDate);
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
    } catch (e) {
      showLoading(false);
      alert('データの読み込みに失敗しました。' + e.message);
      return;
    }
    showLoading(false);

    const rows = [];
    for (const [ymd, day] of Object.entries(dailyData).sort()) {
      const ym = ymd.slice(0, 4) + '-' + ymd.slice(4, 6);
      if (ym < from || ym > to) continue;
      for (const e of (day.entries || [])) {
        if (!e.car && !e.driver) continue;
        const lastEndPfx = getLastEndPrefix(e);
        rows.push(Object.assign({
          date: ymd,
          car: e.car,
          driver: e.driver,
          dest: e.dest,
          empCode: e.empCode || '',
          base: e.base || '',
          aff: sheetOf(e) ? affName(sheetOf(e)) : '',
          startTime: hm(pointMinutes(e, START_PREFIX)),
          startMethod: e[START_PREFIX + 'Method'] || '',
          endTime: lastEndPfx ? hm(pointMinutes(e, lastEndPfx)) : '',  // 翌日は 26:30 の形式
          endMethod: lastEndPfx ? (e[lastEndPfx + 'Method'] || '') : '',
        }, staffOf(day, affById.has(sheetOf(e)) && affById.get(sheetOf(e)).base ? staffKey(ymd, day, affById.get(sheetOf(e))) : e.base || '')));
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
        <th>統括管理者</th><th>運行管理者</th><th>運行管理者②</th><th>補助者</th><th>補助者②</th><th>社員コード</th><th>拠点</th><th>所属の表</th>
      </tr></thead><tbody>`;
    for (const r of rows) {
      html += `<tr>
        <td class="td-mono">${r.date.slice(0, 4)}/${r.date.slice(4, 6)}/${r.date.slice(6, 8)}</td>
        <td>${cell(r.car)}</td><td>${cell(r.driver)}</td><td>${cell(r.dest)}</td>
        <td class="td-mono">${cell(r.startTime)}</td><td class="td-mono">${cell(r.endTime)}</td>
        <td>${cell(r.supervisor)}</td><td>${cell(r.manager)}</td><td>${cell(r.manager2)}</td>
        <td>${cell(r.helper)}</td><td>${cell(r.helper2)}</td><td>${cell(r.empCode)}</td><td>${cell(r.base)}</td><td>${cell(r.aff)}</td>
      </tr>`;
    }
    html += '</tbody></table></div>';
    document.getElementById('list-content').innerHTML = html;
  }

  function exportListCSV() {
    if (!listRows.length) { alert('先に集計を実行してください。'); return; }
    const header = ['日付', '車番', '運転者', '行き先', '乗務前点呼時間', '乗務後点呼時間', '統括管理者', '運行管理者', '運行管理者②', '補助者', '補助者②', '社員コード', '拠点', '所属の表'];
    const lines = [header.join(',')];
    for (const r of listRows) {
      lines.push([
        `${r.date.slice(0, 4)}/${r.date.slice(4, 6)}/${r.date.slice(6, 8)}`,
        r.car, r.driver, r.dest, r.startTime, r.endTime,
        r.supervisor, r.manager, r.manager2, r.helper, r.helper2, r.empCode, r.base, r.aff,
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

  /** マスタを変えると点呼画面に入る氏名も変わるため、表示してから読み直して反映する */
  function renderMasterTables() {
    paintMasterTables();
    loadRosterMaster().then(paintMasterTables).catch(() => { $('vehicle-note').textContent = '「点呼画面に入る氏名」を読み込めませんでした。'; });
  }

  /** 拠点の選択肢。廃止した拠点は、設定が残っている場合だけ出す */
  function baseOptions(selected, blank) {
    const list = [['', blank], ...D.bases.map(b => [b, b])];
    if (selected && !D.bases.includes(selected)) list.push([selected, `⚠ ${selected}（廃止）`]);
    return choiceOptions(list, selected || '');
  }

  /** 執行者の担当の選択肢。拠点のほか、1つの所属だけにもできる */
  function execBaseOptions(selected) {
    const affs = roster.affs.filter(a => a.base && a.id > 0).map(a => ['a' + a.id, a.name]);
    const opts = list => choiceOptions(list, selected || '');
    const known = ['', ...D.bases, ...affs.map(a => a[0])].includes(selected || '');
    return opts([['', '全拠点']]) + `<optgroup label="拠点">${opts(D.bases.map(b => [b, b]))}</optgroup><optgroup label="所属だけ">${opts(affs)}</optgroup>`
      + (known ? '' : opts([[selected, `⚠ ${execBaseName(selected)}（使われていません）`]]));
  }
  function execBaseName(base) {
    return !base ? '全拠点' : isSheetKey(base) ? affName(base.slice(1)) : base;
  }

  function paintBaseTables() {
    $('base-table').innerHTML = `<div class="tbl-wrap"><table><thead><tr><th>拠点</th><th>社員</th><th>状態</th><th></th></tr></thead><tbody>
      ${D.bases.map(b => `<tr><td>${esc(b)}</td><td>${roster.affs.filter(a => a.base === b).reduce((n, a) => n + a.count, 0)}人</td><td>使用中</td>
        <td><button type="button" class="btn btn-secondary btn-sm" data-base-op="retire" data-name="${esc(b)}">廃止</button></td></tr>`).join('')}
      ${D.retired.map(b => `<tr><td>${esc(b)}</td><td>—</td><td>廃止</td>
        <td class="nowrap"><button type="button" class="btn btn-secondary btn-sm btn-gap" data-base-op="add" data-name="${esc(b)}">再開</button>
        <button type="button" class="btn btn-danger btn-sm" data-base-op="delete" data-name="${esc(b)}">削除</button></td></tr>`).join('')}
      </tbody></table></div>`;
    $('aff-table').innerHTML = `<div class="tbl-wrap"><table><thead><tr><th>所属</th><th>社員</th><th>拠点</th><th>点呼執行者</th></tr></thead><tbody>
      ${roster.affs.length ? roster.affs.map(a => a.id <= 0 ? `<tr><td>${esc(a.name)}</td><td>${a.count}人</td><td colspan="2">社員マスタで所属を登録してください</td></tr>` : `<tr><td>${esc(a.name)}</td><td>${a.count}人</td>
        <td><select class="tenrec-sel" data-aff="${a.id}" aria-label="${esc(a.name)}の拠点">
          ${!a.base && !a.set ? '<option value="unset" selected>⚠ 決まっていません</option>' : ''}
          ${D.bases.map(b => `<option value="${esc(b)}" ${b === a.base ? 'selected' : ''}>${esc(b)}</option>`).join('')}
          <option value="" ${!a.base && a.set ? 'selected' : ''}>点呼の対象にしない</option></select></td>
        <td>${a.base ? `<select class="tenrec-sel" data-own-staff="${a.id}" aria-label="${esc(a.name)}の点呼執行者">${choiceOptions([['', '拠点で共通'], ['1', a.own ? `この所属だけ別（${mdLabel(a.own)}から）` : 'この所属だけ別']], a.own ? '1' : '')}</select>` : '—'}</td></tr>`).join('') : '<tr><td colspan="4" class="td-empty">社員マスタを読み込めません</td></tr>'}
      </tbody></table></div>`;
    const unset = roster.affs.filter(a => a.id > 0 && !a.base && !a.set).map(a => a.name);
    $('aff-note').textContent = unset.length ? `次の所属は拠点が決まっていないため、最初の画面に出ません：${unset.join('、')}` : '';
    const lost = execMaster.filter(e => e.base && (isSheetKey(e.base) ? !roster.affs.some(a => a.base && 'a' + a.id === e.base) : !D.bases.includes(e.base))).map(e => e.name);
    $('exec-note').textContent = lost.length ? `廃止した拠点や、点呼の対象でない所属のままの執行者がいます。使う場合は、選び直してください：${lost.join('、')}` : '';
    const cur = $('exec-base').value, veh = $('veh-base').value;
    $('exec-base').innerHTML = execBaseOptions(D.bases.includes(cur) || isSheetKey(cur) ? cur : '');
    $('veh-base').innerHTML = baseOptions(D.bases.includes(veh) ? veh : '', '自動（乗務員の所属）');
  }

  async function changeBase(op, name) {
    const err = $('base-error');
    err.hidden = true;
    if (op === 'retire' || op === 'delete') {
      const n = roster.affs.filter(a => a.base === name).reduce((t, a) => t + a.count, 0);
      const r = await dialog({
        title: `「${name}」を${op === 'retire' ? '廃止' : '削除'}します`,
        message: op === 'delete' ? '点呼記録が1件もない拠点だけ削除できます。' : `この拠点の所属は、新しい入力ができなくなります。過去の記録は残り、いつでも再開できます。${n ? `\n\nこの拠点の所属に社員が ${n}人います。廃止したあと、下の表で新しい拠点を選んでください。` : ''}`,
        buttons: [['', 'キャンセル', 'btn-secondary'], ['ok', op === 'retire' ? '廃止する' : '削除する', 'btn-danger']]
      });
      if (!r.value) return;
    }
    try {
      const res = await ajax('tenrec_base_change', { op, name });
      D.bases = res.bases;
      D.retired = res.retired;
      if (op === 'add') $('base-name').value = '';
      renderMasterTables();
    } catch (e) { err.textContent = e.message; err.hidden = false; }
  }

  function paintMasterTables() {
    paintBaseTables();
    // 執行者マスタ
    let html = `<div class="tbl-wrap"><table>
      <thead><tr><th>名前</th><th>曜日区分</th><th>開始</th><th>終了</th><th>拠点・所属</th><th></th></tr></thead><tbody>`;
    if (!execMaster.length) html += '<tr><td colspan="6" class="td-empty">データなし</td></tr>';
    execMaster.forEach(e => {
      html += `<tr><td>${esc(e.name)}</td><td>${esc(e.day)}</td><td class="td-mono">${esc(e.start || '—')}</td><td class="td-mono">${esc(e.end || '—')}</td>
        <td><select class="tenrec-sel" data-exec-base="${Number(e.id)}" aria-label="${esc(e.name)}の拠点">${execBaseOptions(e.base)}</select></td>
        <td><button type="button" class="btn btn-danger btn-sm" data-exec-delete="${Number(e.id)}">削除</button></td></tr>`;
    });
    html += '</tbody></table></div>';
    $('exec-table').innerHTML = html;

    // 車両・運転者マスタ
    html = `<div class="tbl-wrap"><table>
      <thead><tr>
        <th>ID</th><th>運輸支局</th><th>分類番号</th><th>用途区別</th>
        <th>一連指定番号</th><th>形状</th><th>乗務員</th><th>点呼画面に入る氏名</th><th>拠点</th><th>携帯電話番号</th><th></th>
      </tr></thead><tbody>`;
    if (!vehicleMaster.length) html += '<tr><td colspan="11" class="td-empty">データなし</td></tr>';
    const carOf = new Map(roster.cars.map(c => [c.label, c]));
    const usedName = v => {
      const c = carOf.get(carLabel(v));
      const emp = c && empById.get(String(c.empId));
      return emp ? esc(emp.name) : '—';
    };
    const usedBase = v => {
      const base = (carOf.get(carLabel(v)) || {}).base || '';
      const gone = v.base && !D.bases.includes(v.base) ? `<br><small>⚠ 設定は${esc(v.base)}（廃止）</small>` : '';
      return (base ? esc(base) + (v.base === base ? '' : '<br><small>自動</small>') : '全拠点') + gone;
    };
    const missing = roster.cars.length ? vehicleMaster.filter(v => v.driver && usedName(v) === '—') : [];
    $('vehicle-note').textContent = missing.length
      ? `次の車両は、乗務員が在籍中の社員1人に決まらないため、点呼画面に氏名が入りません。社員マスタの氏名に合わせてください：${missing.map(v => `${carLabel(v)}（${v.driver}）`).join('、')}` : '';
    vehicleMaster.forEach(v => {
      html += `<tr>
        <td class="td-mono">${esc(v.seq || '—')}</td>
        <td>${esc(v.bureau || '—')}</td>
        <td class="td-mono">${esc(v.classNo || '—')}</td>
        <td>${esc(v.usage || '—')}</td>
        <td class="td-mono">${esc(v.num || '—')}</td>
        <td>${esc(v.type || '—')}</td>
        <td>${esc(v.driver || '—')}</td>
        <td>${usedName(v)}</td>
        <td>${usedBase(v)}</td>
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
    const data = { name, day: $('exec-day').value, start: $('exec-start').value, end: $('exec-end').value, base: $('exec-base').value };
    try {
      const res = await ajax('tenrec_exec_save', data);
      execMaster.push(res);
      ['exec-name', 'exec-start', 'exec-end'].forEach(id => { $(id).value = ''; });
      renderMasterTables();
    } catch (e) { alert('追加に失敗しました: ' + e.message); }
  }

  /** 削除の確認。元に戻せないため、対象を示して聞く */
  async function confirmDelete(what, detail) {
    const r = await dialog({ title: `${what}を削除します`, message: `${detail}\n\n元に戻せません。過去の点呼記録に入っている名前や車番は、そのまま残ります。`, buttons: [['', 'キャンセル', 'btn-secondary'], ['ok', '削除する', 'btn-danger']] });
    return !!r.value;
  }

  async function deleteExec(id) {
    const e = execMaster.find(x => x.id === id);
    if (!e || !await confirmDelete('点呼執行者', `${e.name}（${e.day}　${e.start || '—'}～${e.end || '—'}　${execBaseName(e.base)}）`)) return;
    try {
      await ajax('tenrec_exec_delete', { id });
      execMaster = execMaster.filter(e => e.id !== id);
      renderMasterTables();
    } catch (e) { alert('削除に失敗しました'); }
  }

  // ── 執行者 CSV ──
  const EXEC_CSV_COLS = { name: ['執行者', '名前', '氏名'], day: ['曜日区分'], start: ['開始時刻', '開始'], end: ['終了時刻', '終了'], base: ['拠点'] };
  let execCsvItems = [];

  function clearExecCSV(html) {
    $('exec-csv-preview').innerHTML = html || '';
    execCsvItems = [];
  }

  async function handleExecCSV(input) {
    const file = input.files[0];
    if (!file) return;
    clearExecCSV();
    const warn = text => clearExecCSV(`<div class="alert alert-warn">${esc(text)}</div>`);
    showLoading(true);
    try {
      const rows = parseCSV(await readCSVText(file)).filter(r => r.some(c => c));
      const head = (rows[0] || []).map(h => h.replace(/\s/g, ''));
      const cols = {};
      Object.keys(EXEC_CSV_COLS).forEach(k => { cols[k] = head.findIndex(h => EXEC_CSV_COLS[k].includes(h)); });
      const lost = ['name', 'day', 'start', 'end'].filter(k => cols[k] < 0).map(k => EXEC_CSV_COLS[k][0]);
      if (lost.length) { warn(`1行目に見出しが見つかりません：${lost.join('、')}`); return; }
      if (rows.length < 2) { warn('データ行が見つかりません。'); return; }
      const items = rows.slice(1).map(r => {
        const item = {};
        Object.keys(cols).forEach(k => { if (cols[k] >= 0) item[k] = r[cols[k]] || ''; });
        return item;
      });
      const res = await ajax('tenrec_exec_bulk', { items });
      execCsvItems = items;
      paintExecCSV(res.rows);
    } catch (e) {
      warn('読み込めませんでした: ' + e.message);
    } finally {
      input.value = ''; // 直した同じファイルを選び直せるように
      showLoading(false);
    }
  }

  function paintExecCSV(rows) {
    const n = st => rows.filter(r => r.status === st).length;
    const BADGE = { new: ['badge-green', '新規'], same: ['badge-gray', '登録済み'], error: ['badge-red', '登録しません'] };
    $('exec-csv-preview').innerHTML = `<div class="csv-preview-head">
      <span class="csv-preview-count">新規 ${n('new')}件、登録済み ${n('same')}件、登録できない行 ${n('error')}件</span>
      <div class="csv-buttons">
        <button type="button" class="btn btn-secondary btn-sm" data-exec-csv="cancel">✕ キャンセル</button>
        <button type="button" class="btn btn-primary btn-sm" data-exec-csv="commit" ${n('new') ? '' : 'disabled'}>💾 ${n('new')}件を登録</button>
      </div></div>
      <div class="tbl-wrap"><table><thead><tr><th>名前</th><th>曜日区分</th><th>開始</th><th>終了</th><th>拠点</th><th>状態</th></tr></thead><tbody>
      ${rows.map(r => `<tr><td>${esc(r.name || '—')}</td><td>${esc(r.day || '—')}</td><td class="td-mono">${esc(r.start || '—')}</td><td class="td-mono">${esc(r.end || '—')}</td>
        <td>${esc(execBaseName(r.base))}</td><td><span class="badge ${BADGE[r.status][0]}">${BADGE[r.status][1]}</span>${r.note ? `<br><small>${esc(r.note)}</small>` : ''}</td></tr>`).join('')}
      </tbody></table></div>`;
  }

  async function commitExecCSV() {
    showLoading(true);
    try {
      const res = await ajax('tenrec_exec_bulk', { items: execCsvItems, commit: '1' });
      clearExecCSV(`<div class="alert alert-success">✅ 登録完了：新規 ${Number(res.added)}件</div>`);
    } catch (e) {
      clearExecCSV(`<div class="alert alert-warn">登録に失敗しました: ${esc(e.message)}</div>`);
    }
    try {
      execMaster = await ajax('tenrec_exec_get_list');
      renderMasterTables();
    } catch (e) { alert('一覧を読み直せませんでした。ページを再読み込みしてください。'); }
    showLoading(false);
  }

  const EXEC_CSV_HEAD = '執行者,曜日区分,開始時刻,終了時刻,拠点\n';

  function downloadExecCSVTemplate() {
    downloadCSV(EXEC_CSV_HEAD + '山田 太郎,月曜日,8:00,16:59,\n鈴木 花子,月曜日,17:00,31:59,\n', '執行者マスタ_テンプレート.csv');
  }

  function exportExecCSV() {
    downloadCSV(EXEC_CSV_HEAD + execMaster.map(e => [e.name, e.day, e.start, e.end, isSheetKey(e.base) ? '所属:' + affName(e.base.slice(1)) : e.base]
      .map(x => `"${String(x || '').replace(/"/g, '""')}"`).join(',')).join('\n'), `執行者マスタ_${D.today}.csv`);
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
      base: $('veh-base').value,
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
    $('veh-base').value = D.bases.includes(v.base) ? v.base : '';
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
    ['veh-seq', 'veh-bureau', 'veh-class', 'veh-usage', 'veh-num', 'veh-driver', 'veh-tel', 'veh-base', 'veh-employee-code', 'veh-crew-code']
      .forEach(id => { $(id).value = ''; });
    $('veh-lookup-status').textContent = '';
    $('veh-form-title').textContent = '🚛 車両・運転者マスタ（手動追加）';
    $('veh-save-btn').textContent = '＋ 追加';
    $('veh-cancel-btn').style.display = 'none';
  }

  async function deleteVehicle(id) {
    const v = vehicleMaster.find(x => x.id === id);
    if (!v || !await confirmDelete('車両', `${carLabel(v)}${v.driver ? `（乗務員：${v.driver}）` : ''}`)) return;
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

  /** CSV を読む。Excel の「CSV（コンマ区切り）」は Shift_JIS なので、UTF-8 で読めなければ切り替える */
  async function readCSVText(file) {
    const buf = await file.arrayBuffer();
    try { return new TextDecoder('utf-8', { fatal: true }).decode(buf); } catch (e) { return new TextDecoder('shift_jis').decode(buf); }
  }

  function clearCSVPreview() {
    $('csv-preview').innerHTML = '';
    $('csv-file-input').value = '';
    csvPreview = [];
  }

  function handleVehicleCSV(input) {
    const file = input.files[0];
    if (!file) return;
    readCSVText(file).then(text => {
      const rows = parseCSV(text);
      if (rows.length < 2) { $('csv-preview').innerHTML = '<div class="alert alert-warn">データ行が見つかりません。</div>'; return; }
      const hasBase = rows[0].length > 8; // 拠点の列がない以前の CSV では、登録済みの拠点を変えない
      const preview = rows.slice(1).map((r, i) => Object.assign({
        seq: r[0] || String(i + 1), bureau: r[1] || '', classNo: r[2] || '', usage: r[3] || '',
        num: r[4] || '', type: r[5] || 'その他', driver: r[6] || '', tel: r[7] || ''
      }, hasBase ? { base: r[8] || '' } : {})).filter(r => r.bureau || r.classNo || r.num);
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
          <th>形状</th><th>乗務員</th><th>携帯電話番号</th><th>拠点</th><th>状態</th>
        </tr></thead><tbody>`;
      preview.forEach(r => {
        const key = [r.bureau, r.classNo, r.usage, r.num].join('_');
        const exists = vehicleMaster.some(v => [v.bureau, v.classNo, v.usage, v.num].join('_') === key);
        html += `<tr><td>${esc(r.seq)}</td><td>${esc(r.bureau || '—')}</td><td>${esc(r.classNo || '—')}</td>
          <td>${esc(r.usage || '—')}</td><td>${esc(r.num || '—')}</td><td>${esc(r.type)}</td>
          <td>${esc(r.driver || '—')}</td><td>${esc(r.tel || '—')}</td>
          <td>${r.base === undefined ? '変更なし' : !r.base ? '自動' : D.bases.includes(r.base) ? esc(r.base) : `⚠ ${esc(r.base)}は登録がないため、自動にします`}</td>
          <td><span class="badge ${exists ? 'badge-red' : 'badge-green'}">${exists ? '上書き' : '新規'}</span></td></tr>`;
      });
      html += '</tbody></table></div>';
      $('csv-preview').innerHTML = html;
    }).catch(e => alert('CSVを読み込めませんでした: ' + e.message));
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
    downloadCSV('ID,運輸支局,分類番号,用途区別,一連指定番号,形状,乗務員,携帯電話番号,拠点\n1,青森,100,あ,1234,低床冷蔵ウイング,,,\n', '車両マスタ_テンプレート.csv');
  }

  function exportVehicleCSV() {
    const header = 'ID,運輸支局,分類番号,用途区別,一連指定番号,形状,乗務員,携帯電話番号,拠点\n';
    const rows = vehicleMaster.map(v => [v.seq, v.bureau, v.classNo, v.usage, v.num, v.type, v.driver, v.tel, v.base]
      .map(x => `"${String(x || '').replace(/"/g, '""')}"`).join(',')).join('\n');
    downloadCSV(header + rows, `車両マスタ_${new Date().toISOString().slice(0, 10)}.csv`);
  }

  /** 車番ごとに、点呼画面に入る氏名を読み込む */
  async function loadRosterMaster() {
    let list;
    [list, roster] = await Promise.all([ajax('tenrec_employee_get_list'), ajax('tenrec_roster_get')]);
    setEmployees(list);
  }

  async function initMasterPage() {
    document.querySelectorAll('.tenrec-wrap .tab-btn').forEach(btn => {
      btn.addEventListener('click', () => showTab(btn.dataset.tab, btn));
    });
    $('btn-add-exec').addEventListener('click', addExec);
    $('exec-csv-input').addEventListener('change', function () { handleExecCSV(this); });
    $('btn-exec-csv-template').addEventListener('click', downloadExecCSVTemplate);
    $('btn-exec-csv-export').addEventListener('click', exportExecCSV);
    $('exec-csv-preview').addEventListener('click', ev => {
      if (ev.target.dataset.execCsv === 'cancel') clearExecCSV();
      if (ev.target.dataset.execCsv === 'commit') commitExecCSV();
    });
    $('veh-save-btn').addEventListener('click', saveVehicle);
    $('veh-cancel-btn').addEventListener('click', cancelVehicleEdit);
    $('veh-employee-code').addEventListener('blur', () => lookupEmployee('employee_code'));
    $('veh-crew-code').addEventListener('blur', () => lookupEmployee('crew_code'));
    $('csv-file-input').addEventListener('change', function () { handleVehicleCSV(this); });
    $('btn-csv-template').addEventListener('click', downloadVehicleCSVTemplate);
    $('btn-csv-export').addEventListener('click', exportVehicleCSV);

    $('exec-table').addEventListener('change', async ev => {
      if (!ev.target.dataset.execBase) return;
      const e = execMaster.find(x => x.id === Number(ev.target.dataset.execBase));
      try {
        await ajax('tenrec_exec_set_base', { id: e.id, base: ev.target.value });
        e.base = ev.target.value;
      } catch (err) { alert('保存に失敗しました: ' + err.message); }
      paintMasterTables();
    });
    $('btn-add-base').addEventListener('click', () => changeBase('add', $('base-name').value.trim()));
    $('base-table').addEventListener('click', ev => {
      if (ev.target.dataset.baseOp) changeBase(ev.target.dataset.baseOp, ev.target.dataset.name);
    });
    $('aff-table').addEventListener('change', async ev => {
      if (ev.target.dataset.ownStaff !== undefined) {
        try { await ajax('tenrec_aff_own_staff', { aff: ev.target.dataset.ownStaff, own: ev.target.value }); } catch (err) { alert('保存に失敗しました: ' + err.message); }
        renderMasterTables();
        return;
      }
      if (ev.target.dataset.aff === undefined || ev.target.value === 'unset') return;
      try { await ajax('tenrec_roster_set_aff_base', { aff: ev.target.dataset.aff, base: ev.target.value }); } catch (err) { alert('保存に失敗しました: ' + err.message); }
      renderMasterTables();
    });
    const tab = location.hash && document.querySelector(`.tab-btn[data-tab="${CSS.escape(location.hash.slice(1))}"]`);
    if (tab) tab.click();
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
