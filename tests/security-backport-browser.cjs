const {chromium}=require(process.env.TEST_PLAYWRIGHT_MODULE || 'playwright');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.TEST_CHROMIUM || undefined,headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
 try {
  const context=await browser.newContext({viewport:{width:375,height:812},isMobile:true,hasTouch:true});
  const page=await context.newPage(),origin=process.env.TEST_ORIGIN;
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto(origin+'/Q/panel');
  const login=page.locator('#auth-pw');await login.waitFor();
  if (!(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth))) throw Error('mobile overflow');
  console.log('PASS browser mobile login fits viewport');
  await login.fill('fixture-password');await page.locator('#pw-btn').click();
  await page.waitForFunction(()=>typeof initPanel==='function');
  console.log('PASS browser actual password login');
  const cookies=await context.cookies();
  if(!cookies.some(c=>c.name==='Q_panel_session_dev'&&c.httpOnly&&c.sameSite==='Strict')) throw Error('cookie attributes');
  if((await page.evaluate(()=>document.cookie)).includes('Q_panel_session')) throw Error('JS-readable credential');
  console.log('PASS browser credential inaccessible to script');
  await page.reload();await page.waitForFunction(()=>typeof initPanel==='function');
  console.log('PASS browser reload retains session');
  if(!(await page.evaluate(()=>api('system'))).phpVersion && await page.evaluate(async()=> (await fetch('/Q/api/system')).status)!==200) throw Error('authenticated API not working');
  await page.goto(origin+'/Q/dashboard');
  await page.waitForFunction(()=>typeof ws!=='undefined' && ws.readyState===1);
  console.log('PASS browser dashboard WS connected');
  if(errors.length)throw Error(errors.join('; '));
  console.log('PASS browser no uncaught page errors');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
