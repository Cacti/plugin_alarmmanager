// SPDX-License-Identifier: GPL-2.0-or-later
// Dashboard cards against the disposable loopback fixture: order, add/remove, expand, maximize, refresh and permissions.
const {chromium}=require(process.env.ALARMMANAGER_PLAYWRIGHT_MODULE||'playwright');
const assert=require('node:assert/strict');
(async()=>{
 const base=process.env.ALARMMANAGER_BROWSER_URL;
 assert(base&&base.startsWith('http://127.0.0.1:'),'Disposable loopback fixture required');
 const browser=await chromium.launch({headless:true,executablePath:process.env.ALARMMANAGER_BROWSER_BINARY});
 const page=await browser.newPage({viewport:{width:1440,height:1100}}),errors=[];
 page.on('pageerror',error=>errors.push(error.message));
 let checks=0;const check=(condition,label)=>{assert(condition,label);checks++;};
 // The page prints empty cards and fills them afterwards; wait until none still says it is loading.
 const loaded=()=>page.waitForFunction(()=>window.jQuery?.('#alarmmanager_dashboard').data('started')&&![...document.querySelectorAll('#alarmmanager_dashboard .ccEmpty')].some(e=>e.textContent==='Loading…'));
 const login=async user=>{const response=await page.goto(`${base}/__fixture/login?user=${user}&theme=modern`);await loaded();return response;};
 const isCard=request=>(request.postData()||'').includes('action=dashboard_card');
 // Dashboard cards in the order they are shown, and the option values of the Add card list.
 const card=key=>page.locator(`#alarmmanager_dashboard > .ccCard[data-card="${key}"]`);
 const order=()=>page.locator('#alarmmanager_dashboard > .ccCard').evaluateAll(cards=>cards.map(c=>c.dataset.card));
 const addable=()=>page.locator('#alarmmanager_dashboard_add option').evaluateAll(options=>options.map(o=>o.value).filter(Boolean));
 const raised=async()=>Number(await card('transitions').locator('.ccTile').first().locator('.ccTileValue').innerText());
 // Run an action and wait for the server's answer to the layout save it causes.
 async function saved(action){const [response]=await Promise.all([page.waitForResponse(r=>r.request().method()==='POST'&&new URLSearchParams(r.request().postData()).get('action')==='dashboard_layout'),action()]);check((await response.json()).ok===true,'Layout saved');}
 async function reload(){await page.reload();await loaded();}
 try {
  const first=await (await login(1)).text();
  check(first.includes('<p class="ccEmpty">Loading…</p>')&&await raised()>0,'Cards load after the page');
  const defaults=['overview','transitions','severity','source','deliveries','attempts','suppression','endpoints','queues','workers'];
  // A second run on the same fixture starts from the same layout.
  await page.evaluate(layout=>$.post($('#alarmmanager_app').attr('data-url'),{action:'dashboard_layout',layout,__csrf_magic:$('#alarmmanager_dashboard').attr('data-csrf')}),JSON.stringify({order:defaults}));await reload();
  assert.deepEqual(await order(),defaults);checks++;
  // Reorder with the mouse, then with the arrow keys; the order survives a reload.
  const handle=await card('severity').locator('.ccDrag').boundingBox(),target=await card('overview').boundingBox();
  await saved(async()=>{await page.mouse.move(handle.x+handle.width/2,handle.y+handle.height/2);await page.mouse.down();await page.mouse.move(target.x+20,target.y+target.height/2,{steps:12});await page.mouse.up();});
  assert.deepEqual(await order(),['severity',...defaults.filter(key=>key!=='severity')],'Mouse drag moves a card to the front');checks++;
  await saved(async()=>{await card('severity').locator('.ccDrag').focus();await page.keyboard.press('ArrowRight');});
  const moved=['overview','severity',...defaults.filter(key=>!['overview','severity'].includes(key))];
  assert.deepEqual(await order(),moved,'Arrow key moves a card');checks++;
  await saved(()=>card('source').locator('[data-tool=expand]').click());
  await reload();assert.deepEqual(await order(),moved,'Order survives a reload');checks++;
  check(await card('source').getAttribute('data-expanded')==='1','Expanded state survives a reload');
  await saved(()=>card('source').locator('[data-tool=collapse]').click());check(await card('source').getAttribute('data-expanded')==='0','Card collapse');
  // Layout saves go one at a time, so an older save cannot reach the server after a newer one.
  let releaseSave;const saveGate=new Promise(resolve=>{releaseSave=resolve;}),layouts=[];
  await page.route('**/alarmmanager.php*',async route=>{const data=new URLSearchParams(route.request().postData()||'');if(data.get('action')!=='dashboard_layout')return route.fallback();layouts.push(JSON.parse(data.get('layout')));if(layouts.length===1)await saveGate;return route.fallback();});
  await card('source').locator('[data-tool=expand]').click();await page.waitForTimeout(600);await card('source').locator('[data-tool=collapse]').click();await page.waitForTimeout(600);
  check(layouts.length===1,'A layout save waits for the one before it');
  await Promise.all([page.waitForResponse(r=>new URLSearchParams(r.request().postData()||'').get('action')==='dashboard_layout'&&layouts.length===2),releaseSave()]);
  check(layouts[0].expanded.source===true&&layouts[1].expanded.source===undefined,'Layout saves reach the server in the order they were made');await page.unroute('**/alarmmanager.php*');
  await reload();check(await card('source').getAttribute('data-expanded')==='0','The newest layout is the one stored');
  // Remove and add.
  await saved(()=>card('attempts').locator('[data-tool=remove]').click());assert.deepEqual(await addable(),['attempts']);checks++;
  await reload();check(await card('attempts').count()===0,'Removed card stays removed');assert.deepEqual(await addable(),['attempts']);checks++;
  await saved(()=>page.locator('#alarmmanager_dashboard_add').selectOption('attempts',{force:true}));
  check((await order()).at(-1)==='attempts'&&(await addable()).length===0,'Added card is last and no longer offered');
  // Maximize shows the body in a dialog that closes again.
  await card('source').locator('[data-tool=maximize]').click();const dialog=page.locator('.ui-dialog');
  check(await dialog.locator('.ccDialogBody .ccDistRow').count()>0&&(await dialog.innerText()).includes('Source breakdown'),'Maximized card');
  await page.keyboard.press('Escape');check(await dialog.count()===0,'Dialog closes');
  // Refresh in place.
  await card('queues').evaluate(element=>{element.dataset.stale='1';});await card('queues').locator('[data-tool=refresh]').click();await page.waitForFunction(()=>!document.querySelector('.ccCard[data-stale]'));check(await card('queues').count()===1,'Card refreshed in place');
  // The answer to an older refresh that arrives last must not replace the newer one.
  let release,held=0;const gate=new Promise(resolve=>{release=resolve;});
  await page.route('**/alarmmanager.php*',async route=>{if(!(route.request().postData()||'').includes('action=dashboard_card'))return route.fallback();const older=!held++,response=await route.fetch(),answer=await response.json();answer.html=answer.html.replace('data-card=',`data-answer="${older?'older':'newer'}" data-card=`);if(older)await gate;await route.fulfill({response,json:answer});});
  await Promise.all([page.waitForRequest(r=>(r.postData()||'').includes('action=dashboard_card')),card('queues').locator('[data-tool=refresh]').click()]);await card('queues').locator('[data-tool=refresh]').click();await page.waitForFunction(()=>document.querySelector('.ccCard[data-answer=newer]'));
  await Promise.all([page.waitForEvent('requestfinished',r=>(r.postData()||'').includes('action=dashboard_card')),release()]);await page.waitForTimeout(200);
  check(await card('queues').getAttribute('data-answer')==='newer','Late answer to an older refresh is dropped');await page.unroute('**/alarmmanager.php*');
  // A newer refresh that fails keeps its message when an older one finishes after it, and a later success clears it.
  let reopen;const hold=new Promise(resolve=>{reopen=resolve;});held=0;const status=page.locator('#alarmmanager_dashboard_status');
  await page.route('**/alarmmanager.php*',async route=>{if(!isCard(route.request()))return route.fallback();if(held++)return route.abort();const response=await route.fetch();await hold;await route.fulfill({response});});
  await Promise.all([page.waitForRequest(isCard),card('queues').locator('[data-tool=refresh]').click()]);await card('queues').locator('[data-tool=refresh]').click();await page.waitForFunction(()=>document.querySelector('#alarmmanager_dashboard_status').textContent!=='');
  await Promise.all([page.waitForEvent('requestfinished',isCard),reopen()]);await page.waitForTimeout(200);
  check(await status.textContent()!=='','A failed newer refresh keeps its message after an older one finishes');await page.unroute('**/alarmmanager.php*');
  await card('queues').locator('[data-tool=refresh]').click();await page.waitForFunction(()=>document.querySelector('#alarmmanager_dashboard_status').textContent==='');checks++;
  // A card removed while its refresh is running leaves no message behind when that refresh fails.
  let fail;const failing=new Promise(resolve=>{fail=resolve;});
  await page.route('**/alarmmanager.php*',async route=>{if(!isCard(route.request()))return route.fallback();await failing;await route.abort();});
  await Promise.all([page.waitForRequest(isCard),card('suppression').locator('[data-tool=refresh]').click()]);await saved(()=>card('suppression').locator('[data-tool=remove]').click());
  await Promise.all([page.waitForEvent('requestfailed',isCard),fail()]);await page.waitForTimeout(200);
  check(await status.textContent()==='','A card removed during its refresh leaves no message behind');await page.unroute('**/alarmmanager.php*');
  await saved(()=>page.locator('#alarmmanager_dashboard_add').selectOption('suppression',{force:true}));
  // An edit that was not applied must not reach a refreshed card.
  await page.locator('#alarmmanager_filters [name=source]').fill('nosuchsource');await card('transitions').evaluate(element=>{element.dataset.stale='1';});await card('transitions').locator('[data-tool=refresh]').click();await page.waitForFunction(()=>!document.querySelector('.ccCard[data-stale]'));check(await raised()===80,'Refreshed card keeps the applied filters');
  check(await page.evaluate(()=>window.ALARM_BAD===undefined),'Refreshed card text escaped');
  // A rejected save is reported.
  await page.locator('#alarmmanager_dashboard').evaluate(element=>{element.dataset.csrf='invalid';});await card('severity').locator('.ccDrag').focus();await page.keyboard.press('ArrowRight');
  await page.waitForFunction(()=>document.querySelector('#alarmmanager_dashboard_status').textContent!=='');checks++;
  await reload();check((await order())[1]==='severity','Rejected layout was not stored');
  await login(2);
  check(await card('workers').count()===0&&!(await addable()).includes('workers'),'Read-only user is not offered the workers card');
  const refused=await page.evaluate(()=>$.post($('#alarmmanager_app').attr('data-url'),{action:'dashboard_card',card:'workers',expanded:'0',__csrf_magic:$('#alarmmanager_dashboard').attr('data-csrf')},null,'json'));check(Boolean(refused.error)&&refused.html===undefined,'Read-only worker card request refused');
  check(errors.length===0,'No browser runtime errors');
  console.log(`PASS: ${checks} dashboard card checks`);
 } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
