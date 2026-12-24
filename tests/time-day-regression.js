/**
 * 点呼時間を直したときの当日・翌日（admin.js の commitTime・laterDays）の回帰テスト。
 * 実行: node tests/time-day-regression.js　※画面の部品は置き換えて、保存される値と確認の回数だけを見る
 */
const src = require('fs').readFileSync(require('path').join(__dirname, '../admin/assets/admin.js'), 'utf8');
const fn = name => {
  const m = src.match(new RegExp(`\\n  (async )?function ${name}\\([\\s\\S]*?\\n  }\\n`));
  if (!m) throw new Error(`${name} が見つかりません`);
  return m[0];
};
const code = ['pointMinutes', 'hm', 'dayName', 'autoDay', 'startDayChanges', 'laterDays', 'saveTime', 'askStartDay', 'commitTime'].map(fn).join('');
const make = new Function('entry', 'answers', 'others', `
  const PFXS = ['g1','g2','g3','g4','g5','g6','g7'], MAX_DAY = 7, CAN_EDIT = true, asked = [];
  const val = (e, f) => e[f] === undefined || e[f] === null ? '' : String(e[f]);
  const findEntry = () => entry, syncRows = () => {}, mdLabel = x => x, shiftYmd = (y, n) => y + '+' + n, fieldLabel = f => f;
  const updateEntry = (y, r, next) => Object.assign(entry, next);
  const dialog = async o => { asked.push(o); const i = answers.shift(); if (i === undefined) throw new Error('想定外の確認：' + o.message); return { value: o.buttons[i][0] }; };
  const otherRows = () => others;
  ${code}
  return { asked, startDay: n => updateEntry('', '', startDayChanges(entry, n)), type: (p, time) => commitTime({ validity: {}, value: time, focus() {} }, '20261224', 'e1', p) };`);

let failed = 0;
/** steps: [点呼, 時刻][]、answers: 確認で押すボタンの番号 */
async function check(label, start, steps, answers, expected, others = []) {
  const entry = Object.assign({}, start);
  let actual;
  try {
    const t = make(entry, answers, others);
    for (const [p, time] of steps) await (p === '日' ? t.startDay(time) : t.type(p, time));
    actual = ['g1', 'g2', 'g3', 'g4', 'g5'].filter(p => entry[p + 'Time']).map(p => `${p} ${entry[p + 'Time']} ${entry[p + 'Day'] || ''}`.trim()).join('、') + `／残り${answers.length}`;
  } catch (e) { actual = e.message; }
  const ok = actual === expected + '／残り0';
  if (!ok) failed++;
  console.log(`${ok ? 'OK ' : 'NG '} ${label}${ok ? '' : ` 期待「${expected}」実際「${actual}」`}`);
}
(async () => {
  const day = { g1Time: '08:00' }, long = { g1Time: '05:47', g3Time: '09:24', g3Day: '1' };
  await check('当日の時刻は確認しない', day, [['g3', '20:00']], [], 'g1 08:00、g3 20:00 0');
  await check('早い時刻は翌日か確認する', day, [['g3', '02:00']], [1], 'g1 08:00、g3 02:00 1');
  await check('翌日と誤った後に直すと、当日に戻せる', day, [['g3', '02:00'], ['g3', '20:00']], [1, 2], 'g1 08:00、g3 20:00 0');
  // 途中で車両を替え、行が分かれている人
  const car1 = [{ g1Time: '20:00', g3Time: '23:00', g3Day: '0' }];
  await check('2台目：早い時刻は翌日か確認し、後ろの点呼も翌日になる', {}, [['g1', '01:00'], ['g3', '08:00']], [2], 'g1 01:00 1、g3 08:00 1', car1);
  await check('2台目：当日を選べば聞き直さない', {}, [['g1', '06:00'], ['g1', '07:00']], [1], 'g1 07:00 0', car1);
  await check('2台目：1台目より後の時刻は確認しない', {}, [['g1', '23:30']], [], 'g1 23:30', car1);
  await check('2台目：翌日のまま早い時刻どうしで直すなら確認しない', { g1Time: '01:00', g1Day: '1' }, [['g1', '02:00']], [], 'g1 02:00 1', car1);
  await check('2台目：翌日の後で遅い時刻に直すと、どちらの日か聞く', { g1Time: '01:00', g1Day: '1' }, [['g1', '23:30']], [1], 'g1 23:30 0', car1);
  await check('2台目：日を選び直すと、その行の点呼が同じ日数だけ動く', { g1Time: '01:00', g3Time: '08:00', g3Day: '0' }, [['日', 1]], [], 'g1 01:00 1、g3 08:00 1', car1);
  await check('翌日のまま早い時刻どうしで直すなら確認しない', day, [['g3', '02:00'], ['g3', '03:00']], [1], 'g1 08:00、g3 03:00 1');
  await check('24時間を超える勤務は、翌日のまま直せる', long, [['g3', '09:30']], [1], 'g1 05:47、g3 09:30 1');
  await check('元に戻すを選ぶと変えない', long, [['g3', '09:30']], [0], 'g1 05:47、g3 09:24 1');
  await check('途中点呼を直したら、後ろの翌日も直せる', day, [['g2', '02:00'], ['g3', '20:00'], ['g2', '12:00']], [1, 2, 1], 'g1 08:00、g2 12:00 0、g3 20:00 0');
  await check('途中点呼を消しても、後ろの翌日を確認する', day, [['g2', '02:00'], ['g3', '20:00'], ['g2', '']], [1, 1], 'g1 08:00、g3 20:00 0');
  await check('乗務前を直したら、後ろの翌日も直せる', { g1Time: '22:00' }, [['g3', '20:00'], ['g1', '08:00']], [1, 1], 'g1 08:00、g3 20:00 0');
  await check('後ろを変えないことも選べる', { g1Time: '22:00' }, [['g3', '20:00'], ['g1', '08:00']], [1, 0], 'g1 08:00、g3 20:00 1');
  await check('選んで付けた翌日は、乗務前を直しても聞かない', long, [['g1', '06:00']], [], 'g1 06:00、g3 09:24 1');
  console.log(failed ? `\n${failed}件失敗` : '\nすべて成功');
  process.exit(failed ? 1 : 0);
})();
