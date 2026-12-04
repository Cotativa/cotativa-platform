import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const read=(file)=>readFileSync(new URL('../'+file,import.meta.url),'utf8');
const php=read('admin/app/expenses.php');
const js=read('admin/assets/expenses.js');
const css=read('admin/assets/expenses.css');

assert.doesNotThrow(()=>new Function(js),'Expenses browser script must parse');
assert.equal((php.match(/data-expenses-calendar/g)||[]).length,1,'Only one month calendar is allowed');
assert.ok(php.includes('CALENDÁRIO DE GASTOS'),'Calendar needs a meaningful title');
assert.ok(php.includes('data-expenses-year-form'),'Year select must be a native GET form');
assert.ok(php.includes('data-expenses-year="'), 'Initial selection year must be present for History API');
assert.ok(php.includes('data-expenses-month="'), 'Initial selection month must be present for History API');
assert.ok(php.includes('data-expenses-year-select'),'Year selection must be recognized by client');
assert.ok(php.includes("foreach($months as $m=>$name)"),'Every month must get its own link');
assert.ok(php.includes("adm_url('expenses',['year'=>$year,'month'=>$m])"),'Deep links must preserve year and month');
assert.ok(php.includes("aria-current=\"date\""),'Selected month must be accessible');
assert.ok(php.indexOf('expenses-hero')<php.indexOf('data-expenses-calendar'),
  'Monthly calendar must appear immediately after expense hero');
assert.ok(php.indexOf('data-expenses-calendar')<php.indexOf('expenses-kpis'),
  'Monthly calendar must appear before the four KPI cards');
assert.ok(php.indexOf('data-expenses-period-summary')<php.indexOf('expenses-kpis'),
  'Selected-month detail must follow calendar and precede KPI cards');
assert.ok(php.indexOf('data-expenses-calendar')<php.indexOf('data-expense-form'),
  'The calendar must appear above quick entry, not hidden below it');
assert.ok(!php.includes('onchange="this.form.submit()"'),'Year picker must support dynamic navigation and no-JS submit button');
assert.ok(php.includes('data-expenses-period-summary'),'Selected-month headline must exist');
assert.ok(php.includes('if(!$isPeriodAjax) expenses_ensure_recurring_occurrences()'),'Month/year AJAX GET must not expand recurring entries');
assert.ok(php.includes("expenses_money($periodPaid)"),'Paid total must be shown');
assert.ok(php.includes("expenses_money($periodScheduled)"),'Scheduled total must be shown');
assert.ok(php.includes("expenses_money($periodTotal)"),'Total for selected month must be shown');
assert.ok(php.includes("if((string)$row['status']==='paid')"),'Scheduled expenses must not be counted as registered payments');
assert.ok(php.includes('data-expenses-category-period'),'Category graph must update with month');
assert.ok(php.includes('data-expenses-history-period'),'History table must update with month');
assert.ok(php.includes('id="expenses-history"'),'History shortcut must have a target');
assert.ok(php.includes('$st->execute([$start,$end]);'),'Year totals must include future scheduled amounts');
assert.ok(php.includes('o.status<>\'cancelled\''),'Cancelled occurrences must never appear in monthly totals');
assert.ok(js.includes("credentials:'same-origin'"),'Period fetch must stay authenticated and same-origin');
assert.ok(js.includes("cache:'no-store'"),'Filters must not use stale financial totals');
assert.ok(js.includes("new DOMParser().parseFromString(html,'text/html')"),'Month content must come from server-side authoritative rendering');
assert.ok(js.includes('activeRequest.abort()'),'Rapid clicking must abort stale responses');
assert.ok(js.includes("event.ctrlKey || event.metaKey"),'Ctrl/cmd click must preserve new-tab browser behavior');
assert.ok(js.includes('window.history.pushState'),'Filter must update the URL without a reload');
assert.ok(js.includes("window.addEventListener('popstate'"),'Back/forward navigation must restore month');
assert.ok(js.includes('rawMonth===null?initialMonth'),'Back to bare expenses URL must restore initial month');
assert.ok(js.includes('rawYear===null?initialYear'),'Back to bare expenses URL must restore initial year');
assert.ok(js.includes('window.location.assign(url.href)'),'A normal page navigation is required if async enhancement fails');
assert.ok(js.includes("'[data-expenses-calendar]'"),'AJAX must refresh the 12-month calendar');
assert.ok(js.includes("'[data-expenses-period-summary]'"),'AJAX must refresh selected-month totals');
assert.ok(js.includes("'[data-expenses-category-period]'"),'AJAX must refresh category graph');
assert.ok(js.includes("'[data-expenses-history-period]'"),'AJAX must refresh expense rows');
const periodFragmentList=js.slice(js.indexOf('var monthFragments=['),js.indexOf('];',js.indexOf('var monthFragments=['))+2);
assert.ok(!periodFragmentList.includes('data-expense-form'),'Never overwrite unsaved expense form data while filtering');
assert.ok(css.includes('.expenses-month.active'),'The selected month needs a high-contrast state');
assert.ok(css.includes('.expenses-year-apply'),'No-JavaScript year selection must remain functional');
assert.ok(css.includes('@media(max-width:640px)'),'Month cards must remain responsive');
assert.ok(css.includes('grid-template-columns:minmax(205px,.9fr) minmax(0,3.1fr)'),'Desktop monthly overview must fit in one horizontal band');
assert.ok(css.includes('.expenses-selected-header{display:flex;flex-direction:column'),'Month heading must be the first compact column');
assert.ok(css.includes('.expenses-period-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr))'),'All three monthly figures must fit in the same row');
assert.ok(css.includes('.expenses-period-metric{display:flex;flex-direction:column;justify-content:center;gap:4px;min-width:0;min-height:94px'),'Monthly cards must be height-reduced');
assert.ok(css.includes('.expenses-kpi{position:relative;overflow:hidden;display:grid;gap:4px;min-height:102px'),'KPI row must be compact');
assert.ok(css.includes('@media(max-width:1150px)'),'Smaller desktops must stack the header above the three totals');
assert.ok(css.includes('.expenses-period-metric.total{grid-column:1/-1}'),'Mobile must keep the total readable in a compact 2-column layout');
assert.ok(css.includes('.expenses-period-metrics{grid-template-columns:repeat(2,minmax(0,1fr))'),'Mobile cards must not become three overly narrow columns');
assert.ok(php.includes('Resumo dos gastos do período.'),'Verbose monthly summary subtitle must be shortened');
assert.ok(php.includes('Ver lançamentos'),'Compact history link must remain available');

console.log('EXPENSES_MONTH_CALENDAR_SMOKE_OK');
