/**
 * 候補の多い選択欄（admin.js の lazyOptions）の回帰テスト。
 * 実行: node tests/lazy-options-regression.js　※車番は架空
 */
const src = require('fs').readFileSync(require('path').join(__dirname, '../admin/assets/admin.js'), 'utf8');
const fn = name => {
  const m = src.match(new RegExp(`\\n  function ${name}\\([\\s\\S]*?\\n  }\\n`));
  if (!m) throw new Error(`${name} が見つかりません`);
  return m[0];
};
const lazyOptions = new Function(['esc', 'choiceOptions', 'lazyOptions'].map(fn).join('') + 'return lazyOptions;')();
let failed = 0;
const check = (label, actual, expected) => {
  const ok = JSON.stringify(actual) === JSON.stringify(expected);
  if (!ok) failed++;
  console.log(`${ok ? 'OK ' : 'NG '} ${label}${ok ? '' : ` 期待 ${JSON.stringify(expected)} 実際 ${JSON.stringify(actual)}`}`);
};
['pointerdown', 'focus'].forEach(type => {
  const on = {};
  const s = { innerHTML: '', value: '', addEventListener: (t, f) => { on[t] = f; }, removeEventListener: t => { delete on[t]; } };
  let made = 0;
  lazyOptions(s, '1', '車番 <1>', () => { made++; return '全候補'; });
  check(`${type}：最初は今の値だけ`, [s.innerHTML, made], ['<option value="1" selected>車番 &lt;1&gt;</option>', 0]);
  on[type]();
  check(`${type}：触れると全候補が入り、値は変わらない`, [s.innerHTML, s.value, made], ['全候補', '1', 1]);
  check(`${type}：2回目は入れ直さない（選んだ値を消さない）`, Object.keys(on), []);
});
check('車番・運転者・執行者の欄で使っている', ['car', 'driver', 'Exec'].map(k => ({
  car: /lazyOptions\(makeSelectEl\([^;]*rid, 'car'\)/, driver: /function makeDriverSelEl[\s\S]*?lazyOptions\(s,/, Exec: /lazyOptions\(makeSelectEl\([^;]*p \+ 'Exec'\)/
})[k].test(src)), [true, true, true]);
console.log(failed ? `\n${failed}件失敗` : '\nすべて成功');
process.exit(failed ? 1 : 0);
