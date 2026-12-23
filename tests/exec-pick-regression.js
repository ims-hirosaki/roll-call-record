/**
 * 執行者の自動入力（admin.js の resolveExec）の回帰テスト。
 * 実行: node tests/exec-pick-regression.js　※氏名は架空。2026/12/7 は月曜日
 */
const src = require('fs').readFileSync(require('path').join(__dirname, '../admin/assets/admin.js'), 'utf8');
const fn = name => {
  const m = src.match(new RegExp(`\\n  function ${name}\\([\\s\\S]*?\\n  }\\n`));
  if (!m) throw new Error(`${name} が見つかりません`);
  return m[0];
};
const make = new Function('execMaster', ['dateToYMD', 'ymdToDate', 'shiftYmd', 'resolveExec'].map(fn).join('') + 'return resolveExec;');
const x = (name, day, start = '', end = '', base = '') => ({ name, day, start, end, base });
let failed = 0;
const check = (label, list, args, expected) => {
  const actual = make(list)(...args), ok = actual === expected;
  if (!ok) failed++;
  console.log(`${ok ? 'OK ' : 'NG '} ${label}${ok ? '' : ` 期待「${expected}」実際「${actual}」`}`);
};
const week = [
  x('月朝', '月曜日', '00:00', '07:59'), x('月昼', '月曜日', '08:00', '16:59'), x('月夜', '月曜日', '17:00', '23:59'),
  x('月翌朝', '月曜日', '24:00', '31:59'), x('月翌昼', '月曜日', '32:00', '40:59'), x('月翌夜', '月曜日', '41:00', '47:59'),
  x('火朝', '火曜日', '00:00', '07:59'), x('火昼', '火曜日', '08:00', '16:59'), x('水昼', '水曜日', '08:00', '16:59')
];
check('当日の早朝', week, ['20261207', 0, '07:59'], '月朝');
check('当日の境目', week, ['20261207', 0, '08:00'], '月昼');
check('翌日0時は月曜日の24:00', week, ['20261207', 1, '00:00'], '月翌朝');
check('翌日8時は月曜日の32:00', week, ['20261207', 1, '08:00'], '月翌昼');
check('翌日23:59は月曜日の47:59', week, ['20261207', 1, '23:59'], '月翌夜');
check('火曜日が稼働日なら火曜日の行', week, ['20261208', 0, '08:00'], '火昼');
check('24時以降の行がなければ、実際の曜日の行', week, ['20261208', 1, '09:00'], '水昼');
check('登録のない曜日は空', week, ['20261210', 0, '09:00'], '');
const long = [x('通し', '月曜日', '17:00', '31:59')];
check('17:00～31:59 の当日', long, ['20261207', 0, '18:00'], '通し');
check('17:00～31:59 の翌朝', long, ['20261207', 1, '07:59'], '通し');
check('17:00～31:59 の範囲外', long, ['20261207', 1, '08:00'], '');
check('月曜日の行は、火曜日が稼働日の早朝には使わない', long, ['20261208', 0, '03:00'], '');
const old = [x('旧平日', '月～土', '00:00', '23:59'), x('旧日曜', '日曜日', '00:00', '23:59')];
check('以前の「月～土」もそのまま使える', old, ['20261212', 0, '10:00'], '旧平日');
check('以前の登録：土曜日の翌日は日曜日の行', old, ['20261212', 1, '10:00'], '旧日曜');
check('曜日の行を「月～土」より優先', old.concat(week), ['20261207', 0, '09:00'], '月昼');
check('拠点の行を全拠点より優先', week.concat(x('拠点', '全日', '', '', '本社')), ['20261207', 0, '09:00'], '拠点');
check('全日で日をまたぐ時間帯', [x('夜', '全日', '22:00', '05:00')], ['20261207', 0, '03:00'], '夜');
check('全日で日をまたぐ時間帯の範囲外', [x('夜', '全日', '22:00', '05:00')], ['20261207', 0, '12:00'], '');
check('2日後', week, ['20261207', 2, '09:00'], '水昼');
console.log(failed ? `\n${failed}件失敗` : '\nすべて成功');
process.exit(failed ? 1 : 0);
