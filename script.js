'use strict';

const HATCH_MAX = 2000;
const CLICK_PROGRESS = 2;

// ══════════════════════════════════════════
//  STATE
// ══════════════════════════════════════════
const G = {
  username: '',
  coins: 0,
  allTimeCoins: 0,
  sessionEarned: 0,
  hatch: 0,
  cpc: 1,
  cpsBonus: 0,
  hatchSpeed: 0,
  starRank: 0,
  badges: [],
  collection: [],
  isHatching: false,
  sortMode: 'cps',
  multiSelectMode: false,
  multiSelected: new Set(),  // set of pokemon_ids
  hasPassword: false,
  inventory: {},             // item_id -> quantity
  hideHatchModal: false,     // option: skip hatch popup
  hatchPaused: false,        // pause auto-hatching
  completedSetIds: new Set(), // persisted completed sets (never removed on sell)
  xp: 0,                     // total accumulated XP
  level: 1,                  // current level
};

let G_upg   = {};
let G_stars = {};
let _pendingUpg = new Set();

// ── Derived ──────────────────────────────
function pokeCPS()   { return G.collection.reduce((s,p)=>s+(p.base_experience||50)*(p.stack_count||1)/1000,0); }
function totalCPS()  {
  const base = pokeCPS() + G.cpsBonus;
  const mult = 1 + setsBonusCpsPct()/100;
  return +(base * mult).toFixed(3);
}
function totalCPC()  {
  const mult = 1 + setsBonusClickPct()/100;
  return Math.max(1, Math.round(G.cpc * mult));
}
function hatchPct()  { return Math.min(100, G.hatch/HATCH_MAX*100); }
function sellPrice(p){ return Math.max(5, Math.floor((p.base_experience||50)*3)); }

// ══════════════════════════════════════════
//  DOM / UTILS
// ══════════════════════════════════════════
const $   = id => document.getElementById(id);
const esc = s  => String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');

function formatNum(n) {
  const f=parseFloat(n);
  if(!isFinite(f)||isNaN(f)) return '0';
  if(f>=1e15) return (f/1e15).toFixed(2)+'Q';
  if(f>=1e12) return (f/1e12).toFixed(2)+'T';
  if(f>=1e9)  return (f/1e9).toFixed(2)+'B';
  if(f>=1e6)  return (f/1e6).toFixed(2)+'M';
  if(f>=1e3)  return (f/1e3).toFixed(1)+'K';
  return Math.floor(f).toString();
}
function ucfirst(s){ return s?s.charAt(0).toUpperCase()+s.slice(1):s; }

function toast(msg,type='info') {
  const t=document.createElement('div');
  t.className=`toast ${type}`;
  t.textContent=msg;
  $('toastWrap').appendChild(t);
  setTimeout(()=>t.remove(),3500);
}

// ══════════════════════════════════════════
//  API
// ══════════════════════════════════════════
async function api(action, body={}) {
  const r = await fetch(`api.php?action=${action}`,{
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify(body),
  });
  const text = await r.text();
  if(!text.trim()) throw new Error('Server returned empty response');
  let d;
  try { d = JSON.parse(text); } catch(e) { throw new Error('Invalid server response'); }
  if(!r.ok) throw new Error(d.error||r.status);
  return d;
}

// ══════════════════════════════════════════
//  SAVE — debounced + immediate flush on hide/unload
//  FIX: save within 3s of any coin-earning action.
//  sessionEarned is snapshot atomically to avoid race.
// ══════════════════════════════════════════
let _saveTimer = null;
let _saveInFlight = false;

function scheduleSave(delayMs=3000) {
  // Reset the timer so rapid clicks only fire one save
  clearTimeout(_saveTimer);
  _saveTimer = setTimeout(saveProgress, delayMs);
}

async function saveProgress() {
  if(!G.username) return;
  clearTimeout(_saveTimer);
  if(_saveInFlight) {
    // Wait for in-flight save then we're done — coins already being flushed
    await new Promise(r=>{ const t=setInterval(()=>{ if(!_saveInFlight){clearInterval(t);r();} },50); });
    return;
  }
  _saveInFlight = true;

  // Snapshot earned atomically — if save fails we restore
  const earned = Math.floor(G.sessionEarned);
  G.sessionEarned = 0;

  try {
    const d = await api('save',{
      username:     G.username,
      hatch_pct:    +(G.hatch/HATCH_MAX*100).toFixed(4),
      coins_earned: earned,
      account_xp:   Math.floor(G.xp),
    });
    // Sync all stats from DB — picks up any admin edits within 5s
    if(d.total_coins     != null) G.coins     = parseFloat(d.total_coins);
    if(d.coins_per_click != null) G.cpc       = parseInt(d.coins_per_click);
    if(d.cps_bonus       != null) G.cpsBonus  = parseFloat(d.cps_bonus);
    if(d.hatch_speed     != null) G.hatchSpeed= parseFloat(d.hatch_speed);
    const dot=$('saveDot');
    if(dot) dot.title='Saved '+new Date().toLocaleTimeString();
    if(d.new_milestones?.length) d.new_milestones.forEach(m=>toast(`🏅 ${m.label}`,'success'));
  } catch(e) {
    G.sessionEarned += earned; // restore on failure
  } finally {
    _saveInFlight = false;
  }
}

// Flush synchronously on page hide (best effort, ~95% reliable)
function saveSync() {
  if(!G.username) return;
  const body = JSON.stringify({
    username:     G.username,
    hatch_pct:    +(G.hatch/HATCH_MAX*100).toFixed(4),
    coins_earned: Math.floor(G.sessionEarned),
    account_xp:   Math.floor(G.xp),
  });
  // sendBeacon never blocks page unload
  navigator.sendBeacon('api.php?action=save', new Blob([body],{type:'application/json'}));
  G.sessionEarned = 0;
}

// ══════════════════════════════════════════
//  AUTH
// ══════════════════════════════════════════
async function startGame() {
  const username = $('usernameInput').value.trim();
  const password = $('passwordInput').value;
  if(!username||username.length<2){ toast('Enter a name (min 2 chars)','error'); return; }

  try {
    const d = await api('login',{username, password});
    if(d.ok) {
      await loadUser(username, d.needs_password, d.new_account);
    }
  } catch(e) {
    if(e.message==='Wrong password'||e.message.includes('401')) {
      toast('Wrong password!','error');
      $('passwordInput').focus();
    } else {
      toast('Error: '+e.message,'error');
    }
  }
}

async function loadUser(username, needsPassword=false, isNew=false) {
  try {
    const d = await api('load',{username});
    const u = d.user;
    G.username     = username;
    G.coins        = parseFloat(u.total_coins)||0;
    G.allTimeCoins = parseFloat(u.all_time_coins)||0;
    G.sessionEarned= 0;
    G.hatch        = Math.min(HATCH_MAX,(parseFloat(u.current_hatch_progress)||0)/100*HATCH_MAX);
    G.cpc          = Math.max(1,parseInt(u.coins_per_click)||1);
    G.cpsBonus     = parseFloat(u.cps_bonus)||0;
    G.hatchSpeed   = parseFloat(u.hatch_speed)||0;
    G.starRank     = parseInt(u.star_rank)||0;
    G.badges       = u.badges?JSON.parse(u.badges):[];
    G.arenaWins    = parseInt(u.arena_wins)||0;
    G.xp           = parseFloat(u.account_xp)||0;
    // Load persisted completed sets (never lost even if pokemon sold)
    try {
      const savedSets = u.completed_sets ? JSON.parse(u.completed_sets) : [];
      G.completedSetIds = new Set(savedSets);
    } catch(e) { G.completedSetIds = new Set(); }
    if(d.guild_bonus) applyGuildBonus(d.guild_bonus);
    G.level        = xpProgress(G.xp).level;
    G.collection   = (d.collection||[]).map(normalizeP);
    G.hasPassword  = d.has_password;
    // Load inventory
    try {
      const inv = await api('get_inventory',{username});
      G.inventory = {};
      (inv||[]).forEach(r=>{ G.inventory[r.item_id]=(parseInt(r.quantity)||0); });
    } catch(e) {}
    G_upg          = d.upgrades||{};
    G_stars        = d.star_ranks||{};

    localStorage.setItem('pkc_u', username);
    $('loginScreen').style.display='none';
    $('appScreen').style.display='block';
    $('headerUsername').textContent=username;

    renderAll();
    _prevCompletedSets = getCompletedSets();
    initChat(); // don't re-award XP for sets already owned
    loadLeaderboard();
    startLoops();

    if(d.daily_bonus>0) toast(`🎁 Daily bonus! +${formatNum(d.daily_bonus)} coins!`,'success');
    if(d.milestones?.new?.length) d.milestones.new.forEach(m=>setTimeout(()=>toast(`🏅 ${m.label}`,'success'),1200));
    if(isNew) {
      toast(`New account created! Welcome, ${username}! 🎮`,'success');
      if(d.starter) setTimeout(()=>toast(`🎁 You received a starter: ${d.starter.name}!`,'success'),800);
    }
    else toast(`Welcome back, ${username}! 🎮`,'info');

    // Prompt to set password if none set yet
    if(needsPassword) {
      setTimeout(()=>{
        toast('⚠️ No password set — anyone can access your account! Set one in ⚙️ Options.','error');
      },2000);
    }
  } catch(e) {
    if(e.message==='not_authed') {
      // Session expired — destroy PHP session so it doesn't interfere with next login
      try { await api('logout',{}); } catch(_){}
      const hadUsername = G.username || localStorage.getItem('pkc_u') || '';
      localStorage.removeItem('pkc_u');
      G.username = '';
      showLoginScreen();
      // Pre-fill username so they just need to hit login (or enter password)
      if(hadUsername) $('usernameInput').value = hadUsername;
      toast('Session expired — please log in again','info');
    } else {
      toast('Connect failed: '+e.message,'error');
    }
  }
}

function showLoginScreen() {
  $('loginScreen').style.display='flex';
  $('appScreen').style.display='none';
}

async function switchUser() {
  await api('logout',{});
  localStorage.removeItem('pkc_u');
  location.reload();
}

function normalizeP(p) {
  return {
    pokemon_id:      parseInt(p.pokemon_id||p.id||0),
    pokemon_name:    p.pokemon_name||p.name||'???',
    sprite_url:      p.sprite_url||p.sprite||'',
    base_experience: parseInt(p.base_experience||50),
    stack_count:     parseInt(p.stack_count||1),
  };
}

// ══════════════════════════════════════════
//  RENDER ALL
// ══════════════════════════════════════════
function renderAll() {
  updateHUD();
  renderCollection();
  renderShop();
  renderStarRank();
  renderInventory();
  renderPokedex();
  updateXPBar();
  updateGreatBallUI();
}

// ══════════════════════════════════════════
//  HUD
// ══════════════════════════════════════════
function updateHUD() {
  const cps=totalCPS(), pct=hatchPct();
  $('hudCoins').textContent=formatNum(G.coins);
  $('hudCPS').textContent=formatNum(cps)+'/s';
  $('hudCPC').textContent=formatNum(G.cpc);
  $('statCoins').textContent=formatNum(G.coins);
  $('statRank').textContent=G.starRank?'⭐'.repeat(G.starRank):'—';

  const bar=$('hatchFill');
  if(bar){
    bar.style.width=pct.toFixed(2)+'%';
    if(G.hatchSpeed>0&&!G.isHatching){
      bar.style.background='linear-gradient(90deg,#22c55e,#4ade80)';
      bar.style.boxShadow='0 0 10px rgba(74,222,128,0.5)';
    } else {
      bar.style.background='linear-gradient(90deg,#fbbf24,#f59e0b)';
      bar.style.boxShadow='0 0 8px rgba(251,191,36,0.4)';
    }
  }
  $('hatchPct').textContent=(G.hatchPaused?'⏸ ':'')+Math.round(pct)+'%';
  const hs=$('hatchSpeedLabel');
  if(hs){ const capHs=Math.min(100,G.hatchSpeed); hs.textContent=capHs>0?`⚡${capHs.toFixed(2)}%/s`:''; }
  if(shopTab==='upgrades') tickUpgradeButtons();
  const srBtn=$('starRankBtn');
  if(srBtn&&G_stars[G.starRank+1]) srBtn.disabled=G.coins<G_stars[G.starRank+1].cost;
}

// ══════════════════════════════════════════
//  CLICK
// ══════════════════════════════════════════
let _lastClickTime = 0;
function onBallClick(e) {
  if(G.isHatching) return;
  const now = Date.now();
  if(now - _lastClickTime < 100) return; // 100ms minimum between clicks
  _lastClickTime = now;
  const cpc=totalCPC();
  G.coins+=cpc;
  G.sessionEarned+=cpc;
  addXP(XP_PER_CLICK);
  if(!G.hatchPaused) G.hatch=Math.min(HATCH_MAX,G.hatch+CLICK_PROGRESS);
  // When paused: bar doesn't fill — but a manual click at 100% still hatches

  const ball=$('pokeball');
  ball.classList.remove('clicking');
  void ball.offsetWidth;
  ball.classList.add('clicking');
  setTimeout(()=>ball.classList.remove('clicking'),300);

  const wrap=$('ballWrap'), rect=wrap.getBoundingClientRect();
  const el=document.createElement('div');
  el.className='float-coin';
  el.textContent=`+${formatNum(totalCPC())}`;
  el.style.left=((e?.clientX??rect.left+rect.width/2)-rect.left+(Math.random()*40-20))+'px';
  el.style.top=((e?.clientY??rect.top+rect.height/2)-rect.top)+'px';
  wrap.appendChild(el);
  setTimeout(()=>el.remove(),950);

  updateHUD();
  // Manual click always triggers hatch at 100% (even if paused — user explicitly clicked)
  if(G.hatch>=HATCH_MAX) triggerHatch();

  // Great Ball drop: ~0.02% chance per click (1 in 5000)
  if(Math.random() < 0.0002) {
    api('add_item',{username:G.username,item_id:'great_ball',qty:1}).then(d=>{
      G.inventory['great_ball'] = d.quantity;
      renderInventory();
      toast('🔵 You found a Great Ball!','success');
    }).catch(()=>{});
  }
  // Rare candy drop: ~0.1% chance per click
  if(Math.random() < 0.001) {
    api('add_item',{username:G.username,item_id:'rare_candy',qty:1}).then(d=>{
      G.inventory['rare_candy'] = d.quantity;
      renderInventory();
      toast('🍬 You found a Rare Candy!','success');
    }).catch(()=>{});
  }

  // FIX: schedule a save 3s after clicking stops
  scheduleSave(3000);
}

// ══════════════════════════════════════════
//  HATCH
// ══════════════════════════════════════════
async function triggerHatch() {
  if(G.isHatching) return;
  G.isHatching=true;
  G.hatch=HATCH_MAX;
  updateHUD();
  $('pokeball').classList.add('hatching');
  setTimeout(()=>$('pokeball').classList.remove('hatching'),800);
  try {
    const d=await api('hatch',{username:G.username});
    const p=d.pokemon;
    G.hatch=0;
    G.isHatching=false;

    const ex=G.collection.find(c=>c.pokemon_id==p.id);
    if(ex) ex.stack_count++;
    else G.collection.unshift(normalizeP(p));
    renderCollection();
    renderPokedex();
    checkSetXP();
    addXP(XP_PER_HATCH);
    updateHUD();
    if(!G.hideHatchModal) showHatchModal(p);
    saveProgress(); // always save immediately after hatch
  } catch(e) {
    toast('Hatch failed: '+e.message,'error');
    G.hatch=0; G.isHatching=false; updateHUD();
  }
}

function onGreatBallClick(e) {
  if(G.isHatching) return;
  if(!(G.inventory['great_ball']>0)) return;
  const now = Date.now();
  if(now - _lastClickTime < 100) return;
  _lastClickTime = now;
  // Earn coins on click just like regular ball
  const cpc=totalCPC();
  G.coins+=cpc; G.sessionEarned+=cpc;
  addXP(XP_PER_CLICK);

  // Animate great ball
  const gb=$('greatball');
  gb.classList.remove('clicking');
  void gb.offsetWidth;
  gb.classList.add('clicking');
  setTimeout(()=>gb.classList.remove('clicking'),300);

  // Float-up coin
  const wrap=$('greatBallWrap');
  if(wrap){
    const fl=document.createElement('div');
    fl.className='float-coin'; fl.textContent='+'+formatNum(cpc);
    wrap.appendChild(fl); setTimeout(()=>fl.remove(),700);
  }

  updateHUD();
  // Fill hatch bar — same as regular ball
  G.hatch=Math.min(HATCH_MAX,G.hatch+CLICK_PROGRESS);
  if(G.hatch>=HATCH_MAX && !G.hatchPaused) triggerGreatBallHatch();
  scheduleSave(3000);
}

async function triggerGreatBallHatch() {
  if(G.isHatching) return;
  G.isHatching=true;
  G.hatch=HATCH_MAX;
  updateHUD();
  const gb=$('greatball');
  gb.classList.add('hatching');
  setTimeout(()=>gb.classList.remove('hatching'),800);
  try {
    const d=await api('hatch',{username:G.username, ball_type:'great_ball'});
    const p=d.pokemon;
    G.hatch=0;
    G.isHatching=false;
    // Use server-returned quantity (server already consumed it — don't decrement manually)
    if(typeof d.great_ball_qty === 'number') {
      if(d.great_ball_qty <= 0) delete G.inventory['great_ball'];
      else G.inventory['great_ball'] = d.great_ball_qty;
    }
    const ex=G.collection.find(c=>c.pokemon_id==p.id);
    if(ex) {
      ex.stack_count++;
      // Great ball inserts a new row with boosted XP — update local average
      // Recalculate: (old_xp * old_count + new_xp) / new_count
      const newXp = parseInt(p.base_experience||50);
      ex.base_experience = Math.round((ex.base_experience*(ex.stack_count-1) + newXp) / ex.stack_count);
    } else {
      G.collection.unshift(normalizeP(p));
    }
    renderCollection(); renderPokedex(); renderInventory();
    updateGreatBallUI();
    checkSetXP(); addXP(XP_PER_HATCH);
    updateHUD();
    if(!G.hideHatchModal) showHatchModal(p);
    saveProgress();
  } catch(e) {
    toast('Hatch failed: '+e.message,'error');
    G.hatch=0; G.isHatching=false; updateHUD();
  }
}

function updateGreatBallUI() {
  const qty = G.inventory['great_ball']||0;
  const slot = $('greatBallSlot');
  const qtyEl = $('greatBallQty');
  const hint = $('ballHint');
  if(slot) slot.style.display = qty>0 ? '' : 'none';
  if(qtyEl) qtyEl.textContent = '×'+qty;
  if(hint) hint.textContent = qty>0
    ? '⚡ Pokéball for coins · 🔵 Great Ball for 3× XP Pokémon'
    : 'Click the Pokéball to earn coins & hatch Pokémon!';
}


function showHatchModal(p) {
  $('hatchName').textContent=p.name||p.pokemon_name;
  $('hatchSprite').src=p.sprite||p.sprite_url||'';
  $('hatchXp').textContent=`+${((p.base_experience||50)/1000).toFixed(3)} coins/sec${p.great_ball?' 🔵 3× XP!':''}`;
  $('hatchTypes').innerHTML=(p.types||[]).map(t=>`<span class="type-badge type-${t.toLowerCase()}">${t}</span>`).join('');
  $('hatchMeta').textContent=p.height?`Height: ${(p.height/10).toFixed(1)}m · Weight: ${(p.weight/10).toFixed(1)}kg`:'';
  $('hatchModalOverlay').classList.add('open');
}
function closeHatchModal(){ $('hatchModalOverlay').classList.remove('open'); G.isHatching=false; /* isHatching already false, this is just belt-and-suspenders */ }

// ══════════════════════════════════════════
//  COLLECTION + MULTI-SELECT
// ══════════════════════════════════════════
function getSorted() {
  const a=[...G.collection];
  switch(G.sortMode){
    case 'cps':   return a.sort((x,y)=>(y.base_experience*y.stack_count)-(x.base_experience*x.stack_count));
    case 'count': return a.sort((x,y)=>y.stack_count-x.stack_count);
    case 'name':  return a.sort((x,y)=>(x.pokemon_name||'').localeCompare(y.pokemon_name||''));
    default:      return a;
  }
}

function renderCollection() {
  const unique=G.collection.length;
  const total=G.collection.reduce((s,p)=>s+p.stack_count,0);
  $('collectionCount').textContent=unique;
  $('collectionTotal').textContent=`${total} total`;
  $('statCaught').textContent=unique;
  ['cps','count','name','newest'].forEach(s=>{ const b=$(`sort-${s}`); if(b) b.classList.toggle('active',G.sortMode===s); });

  // Update multi-select toolbar visibility
  const msBar=$('multiSelectBar');
  if(msBar) msBar.style.display=G.multiSelectMode?'flex':'none';
  const msBtn=$('multiSelectBtn');
  if(msBtn){
    msBtn.textContent=G.multiSelectMode?'✕ Cancel':'☑ Select';
    msBtn.classList.toggle('active',G.multiSelectMode);
  }

  const grid=$('collectionGrid');
  if(!unique){ grid.innerHTML='<div class="collection-empty">🥚 No Pokémon yet.<br>Keep clicking!</div>'; return; }

  grid.innerHTML=getSorted().map(p=>{
    const cpsP=+(p.base_experience*p.stack_count/1000).toFixed(3);
    const sel=G.multiSelectMode&&G.multiSelected.has(p.pokemon_id);
    if(G.multiSelectMode) {
      return `<div class="poke-thumb ${sel?'multi-selected':''}" onclick="toggleMultiSelect(${p.pokemon_id})">
        <div class="multi-check">${sel?'✓':''}</div>
        <img src="${esc(p.sprite_url)}" alt="${esc(p.pokemon_name)}" loading="lazy"
          onerror="this.src='https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/0.png'">
        ${p.stack_count>1?`<div class="stack-badge">×${p.stack_count}</div>`:''}
        <div class="poke-thumb-name">${esc(p.pokemon_name)}</div>
      </div>`;
    }
    return `<div class="poke-thumb" onclick="openPokeModal(${p.pokemon_id})">
      <img src="${esc(p.sprite_url)}" alt="${esc(p.pokemon_name)}" loading="lazy"
        onerror="this.src='https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/0.png'">
      ${p.stack_count>1?`<div class="stack-badge">×${p.stack_count}</div>`:''}
      <div class="poke-cps-badge">⚡${cpsP}/s</div>
      <div class="poke-thumb-name">${esc(p.pokemon_name)}</div>
    </div>`;
  }).join('');

  updateMultiSelectBar();
}

function setSort(s){ G.sortMode=s; renderCollection(); }

function toggleMultiSelectMode() {
  G.multiSelectMode=!G.multiSelectMode;
  G.multiSelected.clear();
  renderCollection();
}

function toggleMultiSelect(pid) {
  if(G.multiSelected.has(pid)) G.multiSelected.delete(pid);
  else G.multiSelected.add(pid);
  renderCollection();
}

function selectAllCollection() {
  G.collection.forEach(p=>G.multiSelected.add(p.pokemon_id));
  renderCollection();
}

function updateMultiSelectBar() {
  const bar=$('multiSelectBar'); if(!bar) return;
  const count=G.multiSelected.size;
  const totalValue=Array.from(G.multiSelected).reduce((s,pid)=>{
    const p=G.collection.find(c=>c.pokemon_id==pid);
    return s+(p?sellPrice(p)*p.stack_count:0);
  },0);
  const info=$('multiSelectInfo');
  if(info) info.textContent=count>0?`${count} selected · 🪙${formatNum(totalValue)}`:'Select Pokémon to sell';
  const sellBtn=$('multiSellBtn');
  if(sellBtn) sellBtn.disabled=count===0;
}

async function sellMultiSelected() {
  if(G.multiSelected.size===0) return;
  const ids=Array.from(G.multiSelected);
  const totalVal=ids.reduce((s,pid)=>{ const p=G.collection.find(c=>c.pokemon_id==pid); return s+(p?sellPrice(p)*p.stack_count:0); },0);
  try {
    const d=await api('sell_multi',{username:G.username,pokemon_ids:ids});
    G.coins+=d.total_earned;
    G.sessionEarned+=d.total_earned;
    // Remove sold from local collection
    G.collection=G.collection.filter(p=>!G.multiSelected.has(p.pokemon_id));
    G.multiSelected.clear();
    G.multiSelectMode=false;
    renderCollection();
    updateHUD();
    toast(`Sold ${d.sold.length} Pokémon for 🪙${formatNum(d.total_earned)}`,'success');
    scheduleSave(500);
  } catch(e){ toast('Sell failed: '+e.message,'error'); }
}

// ── Pokemon inspect modal ────────────────
let _modalId=null;

async function openPokeModal(pid) {
  if(G.multiSelectMode){ toggleMultiSelect(pid); return; }
  const p=G.collection.find(c=>c.pokemon_id==pid); if(!p) return;
  _modalId=pid;
  const sp=sellPrice(p);
  $('pmId').textContent=`#${String(pid).padStart(3,'0')}`;
  $('pmName').textContent=p.pokemon_name;
  $('pmSprite').src=p.sprite_url;
  $('pmCount').textContent=`×${p.stack_count}`;
  $('pmXp').textContent=p.base_experience;
  $('pmCPS').textContent=`${+(p.base_experience*p.stack_count/1000).toFixed(3)} coins/sec`;
  $('pmSellPrice').textContent=`🪙 ${formatNum(sp)} each`;
  $('pmSellAllPrice').textContent=p.stack_count>1?`🪙 ${formatNum(sp*p.stack_count)} total`:'';
  $('pmSellAllBtn').style.display=p.stack_count>1?'':'none';
  $('pmTypes').innerHTML='';
  $('pmMeta').textContent='';
  $('pmStats').innerHTML='<div class="pm-loading">Loading…</div>';
  const tc=$('pmTradeContainer');
  if(tc) {
    const canFuse = p.stack_count >= 3;
    tc.innerHTML=`<button class="btn btn-trade btn-full" onclick="openTradeCreate(${pid})">🔄 List for Trade</button>
    ${canFuse?`<button style="background:rgba(167,139,250,.15);border:1px solid rgba(167,139,250,.3);color:#a78bfa;border-radius:8px;width:100%;padding:.42rem;font-weight:800;font-size:.8rem;cursor:pointer;margin-top:.35rem;font-family:Nunito,sans-serif" onclick="closePokeModal();openFuseModal(${pid})">✨ Fuse (×3 → 1 ⭐ copy, 3× XP)</button>`:''}`;
  }
  $('pokeModal').classList.add('open');
  try {
    const r=await fetch(`https://pokeapi.co/api/v2/pokemon/${pid}`);
    const data=await r.json();
    $('pmTypes').innerHTML=(data.types||[]).map(t=>`<span class="type-badge type-${t.type.name}">${ucfirst(t.type.name)}</span>`).join('');
    $('pmMeta').textContent=`Height: ${(data.height/10).toFixed(1)}m · Weight: ${(data.weight/10).toFixed(1)}kg`;
    $('pmStats').innerHTML=(data.stats||[]).map(s=>{
      const v=s.base_stat,pct=Math.min(100,Math.round(v/255*100)),nm=s.stat.name.replace('special-','Sp.').replace('-',' ');
      return `<div class="pm-stat-row"><div class="pm-stat-name">${nm}</div><div class="pm-stat-val">${v}</div><div class="pm-stat-bar-bg"><div class="pm-stat-bar-fill" style="width:${pct}%;background:${statColor(v)}"></div></div></div>`;
    }).join('');
  } catch(e){ $('pmStats').innerHTML='<div class="pm-loading" style="color:var(--red)">Could not load stats</div>'; }
}
function closePokeModal(){ $('pokeModal').classList.remove('open'); _modalId=null; }
function statColor(v){ if(v>=100) return '#4ade80'; if(v>=70) return '#fbbf24'; if(v>=45) return '#f97316'; return '#f87171'; }

async function sellPokemon(sellAll) {
  if(!_modalId) return;
  try {
    const d=await api('sell_pokemon',{username:G.username,pokemon_id:_modalId,sell_all:sellAll});
    G.coins+=d.earned; G.sessionEarned+=d.earned;
    if(d.remaining===0){ G.collection=G.collection.filter(c=>c.pokemon_id!=_modalId); closePokeModal(); }
    else { const p=G.collection.find(c=>c.pokemon_id==_modalId); if(p) p.stack_count=d.remaining; openPokeModal(_modalId); }
    renderCollection(); updateHUD();
    toast(`Sold for 🪙${formatNum(d.earned)}`,'success');
    scheduleSave(500);
  } catch(e){ toast('Sell failed','error'); }
}

// ══════════════════════════════════════════
//  SHOP TABS
// ══════════════════════════════════════════
let shopTab='upgrades';
function setShopTab(t){
  shopTab=t;
  ['upgrades','stars','trade','badges','arena','guild'].forEach(k=>{
    const btn=$(`shopTab-${k}`),pnl=$(`shopPanel-${k}`);
    if(btn) btn.classList.toggle('active',k===t);
    if(pnl) pnl.style.display=k===t?'':'none';
  });
  if(t==='trade') renderTradePanel();
  if(t==='badges') renderBadgesPanel();
  if(t==='arena') renderArenaPanel();
  if(t==='guild') renderGuildPanelFull();
}

// ── Upgrades ──────────────────────────────
const UPG_GROUPS=[
  {label:'👆 Click Power',   keys:['click_1','click_5','click_25','click_100']},
  {label:'⚡ Passive Income', keys:['cps_1','cps_5','cps_20']},
  {label:'🥚 Hatch Speed',   keys:['hatch_1','hatch_5','hatch_20']},
];
function renderShop(){ renderUpgrades(); renderStarRank(); }
function renderUpgrades(){
  const list=$('shopList');
  if(!Object.keys(G_upg).length){ list.innerHTML='<div style="color:var(--muted);font-size:0.8rem;padding:0.5rem">Loading…</div>'; return; }
  list.innerHTML=UPG_GROUPS.map(g=>`
    <div class="upgrade-group">
      <div class="upgrade-group-label">${g.label}</div>
      ${g.keys.map(key=>{
        const u=G_upg[key]; if(!u) return '';
        const can=G.coins>=u.cost, pct=G.coins>0?Math.min(100,Math.round(G.coins/u.cost*100)):0, locked=_pendingUpg.has(key);
        return `<div class="upgrade-item" id="uitem-${key}">
          <div class="upgrade-info">
            <div class="upgrade-name">${u.icon} ${u.label}</div>
            <div class="upgrade-desc">Owned: <strong style="color:var(--yellow)">${u.times_bought}</strong> &nbsp;·&nbsp; After: <strong>${formatNum(u.next_cost)}🪙</strong></div>
            <div class="upgrade-afford-bar" id="ubar-${key}"><div class="upgrade-afford-fill ${can?'can-afford':''}" style="width:${pct}%"></div></div>
          </div>
          <div style="display:flex;flex-direction:column;align-items:flex-end;gap:0.3rem">
            <div class="upgrade-cost ${can?'affordable':''}" id="ucost-${key}">🪙${formatNum(u.cost)}</div>
            <button class="btn btn-buy" id="ubtn-${key}" onclick="buyUpgrade('${key}')" ${can&&!locked?'':'disabled'}>${locked?'…':'Buy'}</button>
          </div>
        </div>`;
      }).join('')}
    </div>`).join('');
}
function tickUpgradeButtons(){
  Object.values(G_upg).forEach(u=>{
    const btn=$(`ubtn-${u.key}`),costEl=$(`ucost-${u.key}`),barWrap=$(`ubar-${u.key}`);
    if(!btn||_pendingUpg.has(u.key)) return;
    const can=G.coins>=u.cost;
    btn.disabled=!can;
    if(costEl){ costEl.textContent='🪙'+formatNum(u.cost); costEl.className='upgrade-cost'+(can?' affordable':''); }
    const bar=barWrap?.querySelector('.upgrade-afford-fill');
    if(bar){ bar.style.width=(G.coins>0?Math.min(100,Math.round(G.coins/u.cost*100)):0)+'%'; bar.className='upgrade-afford-fill'+(can?' can-afford':''); }
  });
}
async function buyUpgrade(key){
  if(_pendingUpg.has(key)) return;
  _pendingUpg.add(key);
  const btn=$(`ubtn-${key}`); if(btn){ btn.disabled=true; btn.textContent='…'; }
  try {
    // Always flush current coin count to DB before buying — the server checks DB balance
    await saveProgress();
    const d=await api('buy_upgrade',{username:G.username,type:key});
    G.coins=parseFloat(d.total_coins); G.cpc=parseInt(d.coins_per_click); G.cpsBonus=parseFloat(d.cps_bonus); G.hatchSpeed=parseFloat(d.hatch_speed);
    if(G_upg[key]){ G_upg[key].times_bought=d.times_bought; G_upg[key].cost=d.cost; G_upg[key].next_cost=d.next_cost; }
    renderUpgrades(); updateHUD();
    const item=$(`uitem-${key}`); if(item){ item.style.background='rgba(251,191,36,0.12)'; setTimeout(()=>item.style.background='',400); }
    toast(`✅ ${G_upg[key]?.icon||''} Bought! Paid 🪙${formatNum(d.cost_paid)} · Next: 🪙${formatNum(d.cost)}`,'success');
    scheduleSave(1000);
  } catch(e){
    if(e.message.includes('402')) toast(`Not enough coins! Need 🪙${formatNum(G_upg[key]?.cost)}`,'error');
    else toast('Error: '+e.message,'error');
    renderUpgrades();
  } finally { _pendingUpg.delete(key); }
}

// ── Star Rank ──────────────────────────────
function renderStarRank(){
  const panel=$('shopPanel-stars'); if(!panel) return;
  const labels={0:'⬜ No Rank',1:'⭐ Bronze',2:'⭐⭐ Silver',3:'⭐⭐⭐ Gold',4:'🌟 Master',5:'💠 Champion',6:'🔮 Legend',7:'🌀 Mythic',8:'👑 Eternal'};
  const next=G.starRank+1,maxR=Object.keys(G_stars).length; // up to 8
  let html=`<div class="star-rank-current"><div class="star-rank-label">Current Rank</div><div class="star-rank-name">${labels[G.starRank]||'🌟 Master'}</div></div>`;
  if(next<=maxR&&G_stars[next]){
    const ri=G_stars[next],can=G.coins>=ri.cost;
    html+=`<div class="star-rank-next"><div class="star-rank-label">Next Rank</div><div class="star-rank-name">${labels[next]}</div>
      <div class="star-rank-bonuses"><span class="rank-bonus">+${ri.click_bonus} Click</span><span class="rank-bonus">+${ri.cps_bonus}/s CPS</span><span class="rank-bonus">+${ri.hatch_bonus}%/s Hatch</span></div>
      <div style="margin-top:0.75rem"><div class="upgrade-cost ${can?'affordable':''}" style="margin-bottom:0.4rem">🪙${formatNum(ri.cost)}</div>
      <button class="btn btn-yellow btn-full" id="starRankBtn" onclick="buyStarRank()" ${can?'':'disabled'}>⭐ Prestige Up</button></div></div>`;
  } else html+=`<div style="text-align:center;padding:1.5rem;color:var(--yellow);font-family:'Fredoka One',cursive;font-size:1.1rem">🌟 Max Rank!</div>`;
  html+=`<div style="font-size:0.72rem;color:var(--muted);margin-top:0.75rem;text-align:center">Flat permanent bonuses to click, CPS, and hatch speed.</div>`;
  panel.innerHTML=html;
}
async function buyStarRank(){
  const btn=$('starRankBtn'); if(btn){btn.disabled=true;btn.textContent='…';}
  try {
    await saveProgress(); // flush current coins to DB before server checks balance
    const d=await api('buy_star_rank',{username:G.username});
    G.coins=parseFloat(d.total_coins); G.cpc=parseInt(d.coins_per_click); G.cpsBonus=parseFloat(d.cps_bonus); G.hatchSpeed=parseFloat(d.hatch_speed); G.starRank=parseInt(d.star_rank);
    renderAll(); toast(`🌟 Ranked up! ${d.rank_info.label}`,'success'); scheduleSave(500);
  } catch(e){ toast(e.message.includes('402')?'Not enough coins!':'Error: '+e.message,'error'); renderStarRank(); }
}

// ══════════════════════════════════════════
//  TRADING POST
// ══════════════════════════════════════════
let _tradeList=[];
async function renderTradePanel(){
  const panel=$('shopPanel-trade'); if(!panel) return;
  panel.innerHTML='<div style="color:var(--muted);text-align:center;padding:1rem;font-size:0.8rem">Loading trades…</div>';
  try{ _tradeList=await api('trade_list',{}); } catch(e){ _tradeList=[]; }
  const myTrades=_tradeList.filter(t=>t.offerer===G.username);
  const openTrades=_tradeList.filter(t=>t.offerer!==G.username);
  let html='';
  if(myTrades.length){
    html+='<div class="trade-section-label">📋 Your Listings</div>';
    html+=myTrades.map(t=>`<div class="trade-card mine"><img class="trade-sprite" src="${esc(t.offer_sprite)}" onerror="this.style.display='none'"><div class="trade-info"><div class="trade-name">${esc(t.offer_pokemon_name)} ×${t.offer_count} <span style="color:var(--muted);font-size:0.7rem">XP: ${t.offer_base_exp}</span></div><div class="trade-want">${t.want_description?esc(t.want_description):'Any trade'}</div></div><button class="btn btn-ghost" style="font-size:0.7rem;padding:0.3rem 0.6rem" onclick="cancelTrade(${t.id})">Cancel</button></div>`).join('');
  }
  html+='<div class="trade-section-label">➕ New Listing</div>';
  if(!G.collection.length) html+='<div style="color:var(--muted);font-size:0.8rem;text-align:center;padding:0.5rem">Catch some Pokémon first!</div>';
  else {
    // Show each XP variant separately (don't stack) so user knows exactly what they're trading
    const tradeItems = [];
    G.collection.forEach(p=>{
      // Each entry in G.collection is already one XP-variant group; show it individually
      for(let i=0;i<p.stack_count;i++) tradeItems.push(p);
    });
    // Sort by base_experience desc
    tradeItems.sort((a,b)=>b.base_experience-a.base_experience);
    // Build searchable dropdown
    html+=`<div class="trade-form">
      <input class="input" id="tradePokeSearch" type="text" placeholder="Search Pokémon to trade…" style="font-size:0.8rem;padding:0.4rem 0.6rem;margin-bottom:.35rem" oninput="filterTradeOffer(this.value)">
      <select class="input" id="tradeOfferPoke" size="4" style="font-size:0.78rem;padding:0.3rem 0.4rem;height:auto">
        ${tradeItems.map((p,i)=>`<option value="${p.pokemon_id}" data-xp="${p.base_experience}" data-name="${p.pokemon_name.toLowerCase()}">${esc(p.pokemon_name)} — XP: ${p.base_experience} · CPS: ${(p.base_experience/1000).toFixed(3)}</option>`).join('')}
      </select>
      <div style="display:flex;gap:0.5rem;align-items:center;margin-top:.35rem">
        <input class="input" id="tradeWantDesc" type="text" placeholder="What you want…" maxlength="100" style="font-size:0.8rem;padding:0.4rem 0.6rem;flex:1">
        <button class="btn btn-trade" onclick="submitTrade()" style="white-space:nowrap">📨 List</button>
      </div>
    </div>`;
  }
  html+='<div class="trade-section-label" style="display:flex;align-items:center;justify-content:space-between">🔄 Available Trades<input id="tradeSearch" class="input" type="text" placeholder="Search…" style="width:100px;font-size:0.72rem;padding:0.2rem 0.5rem" oninput="filterTrades(this.value)"></div>';
  html+='<div id="tradeListWrap">';
  if(openTrades.length){
    html+=openTrades.map(t=>`<div class="trade-card" data-name="${t.offer_pokemon_name.toLowerCase()}"><img class="trade-sprite" src="${esc(t.offer_sprite)}" onerror="this.style.display='none'"><div class="trade-info"><div class="trade-name">${esc(t.offer_pokemon_name)} ×${t.offer_count} <span style="color:var(--muted);font-size:0.7rem">XP: ${t.offer_base_exp}</span></div><div class="trade-trainer">by <strong>${esc(t.offerer)}</strong></div><div class="trade-want">${t.want_description?esc(t.want_description):'Any trade'}</div></div><button class="btn btn-trade" style="font-size:0.7rem;padding:0.35rem 0.6rem" onclick="openAcceptTrade(${t.id})">Accept</button></div>`).join('');
  } else {
    html+='<div style="color:var(--muted);font-size:0.8rem;text-align:center;padding:0.75rem">No open trades yet.</div>';
  }
  html+='</div>'; // close tradeListWrap
  panel.innerHTML=html;
}
function filterTrades(q) {
  const wrap=$('tradeListWrap'); if(!wrap) return;
  const term=q.toLowerCase().trim();
  wrap.querySelectorAll('.trade-card').forEach(el=>{
    const name=el.dataset.name||'';
    el.style.display=(!term||name.includes(term))?'':'none';
  });
}

function filterTradeOffer(q) {
  const sel=$('tradeOfferPoke'); if(!sel) return;
  const term=q.toLowerCase();
  Array.from(sel.options).forEach(opt=>{
    opt.hidden = term && !opt.dataset.name.includes(term);
  });
  // Auto-select first visible
  const first=Array.from(sel.options).find(o=>!o.hidden);
  if(first) sel.value=first.value;
}

async function submitTrade(){
  const pid=parseInt($('tradeOfferPoke').value);
  const want=($('tradeWantDesc').value||'').trim();
  const p=G.collection.find(c=>c.pokemon_id==pid);
  if(!p){ toast('Select a Pokémon to trade','error'); return; }
  try {
    await api('trade_create',{username:G.username,pokemon_id:pid,offer_count:1,want_description:want});
    const idx=G.collection.findIndex(c=>c.pokemon_id==pid);
    if(idx>-1){ G.collection[idx].stack_count-=1; if(G.collection[idx].stack_count<=0) G.collection.splice(idx,1); }
    renderCollection(); toast('Trade listed!','success'); renderTradePanel();
  } catch(e){ toast('Error: '+e.message,'error'); }
}
async function cancelTrade(id){
  try {
    await api('trade_cancel',{username:G.username,trade_id:id});
    toast('Trade cancelled — Pokémon returned','info');
    const d=await api('load',{username:G.username});
    G.collection=(d.collection||[]).map(normalizeP);
    renderCollection(); renderTradePanel();
  } catch(e){ toast('Error: '+e.message,'error'); }
}
let _acceptTradeId=null;
function openAcceptTrade(tid){
  _acceptTradeId=tid;
  const trade=_tradeList.find(t=>t.id==tid); if(!trade) return;
  $('atmTitle').textContent=`Accept trade from ${trade.offerer}`;
  $('atmOffer').textContent=`You receive: ${trade.offer_pokemon_name} ×${trade.offer_count}`;
  $('atmWant').textContent=trade.want_description?`They want: ${trade.want_description}`:'They accept anything';
  $('atmGivePoke').innerHTML=G.collection.map(p=>`<option value="${p.pokemon_id}">${esc(p.pokemon_name)} ×${p.stack_count} (xp:${p.base_experience})</option>`).join('')||'<option value="">No Pokémon</option>';
  $('acceptTradeModal').classList.add('open');
}
function closeAcceptTradeModal(){ $('acceptTradeModal').classList.remove('open'); _acceptTradeId=null; }
async function confirmAcceptTrade(){
  if(!_acceptTradeId) return;
  const pid=parseInt($('atmGivePoke').value);
  if(!pid){ toast('Select a Pokémon to give','error'); return; }
  try {
    const d=await api('trade_accept',{username:G.username,trade_id:_acceptTradeId,give_pokemon_ids:[pid]});
    toast(`✅ Trade complete! Got ${d.received_name}, gave ${d.gave_name}`,'success');
    closeAcceptTradeModal();
    const ld=await api('load',{username:G.username});
    G.collection=(ld.collection||[]).map(normalizeP);
    renderCollection(); renderTradePanel();
  } catch(e){ toast('Trade failed: '+e.message,'error'); }
}
function openTradeCreate(pid){
  setShopTab('trade');
  setTimeout(()=>{ const sel=$('tradeOfferPoke'); if(sel) sel.value=pid; },100);
}


// ══════════════════════════════════════════
//  BADGES / QUESTS PANEL
// ══════════════════════════════════════════
const BADGE_DEFS = [
  // Coins milestones
  {id:'coins_1k',   emoji:'💵', label:'First Thousand',  desc:'Earn 1,000 coins total',        type:'coins',  thresh:1000},
  {id:'coins_10k',  emoji:'💰', label:'Ten Grand',        desc:'Earn 10,000 coins total',       type:'coins',  thresh:10000},
  {id:'coins_100k', emoji:'🤑', label:'High Roller',      desc:'Earn 100,000 coins total',      type:'coins',  thresh:100000},
  {id:'coins_1m',   emoji:'💎', label:'Millionaire',      desc:'Earn 1,000,000 coins total',    type:'coins',  thresh:1000000},
  {id:'coins_10m',  emoji:'🚀', label:'Ten Million',      desc:'Earn 10,000,000 coins total',   type:'coins',  thresh:10000000},
  // Catching milestones
  {id:'caught_10',  emoji:'🎯', label:'Catcher',          desc:'Catch 10 unique Pokémon',       type:'caught', thresh:10},
  {id:'caught_50',  emoji:'🏆', label:'Elite Trainer',    desc:'Catch 50 unique Pokémon',       type:'caught', thresh:50},
  {id:'caught_100', emoji:'👑', label:'Pokémaster',       desc:'Catch 100 unique Pokémon',      type:'caught', thresh:100},
  // Arena — hidden for now (arena not yet public)
  // {id:'arena_10', emoji:'⚔️', label:'Gladiator', desc:'Win 10 arena battles', type:'arena', thresh:10},
  // Ranks
  {id:'rank_1',     emoji:'⭐', label:'Rising Star',       desc:'Reach Bronze rank',             type:'rank',   thresh:1},
  {id:'rank_4',     emoji:'🌟', label:'Master Trainer',    desc:'Reach Master rank',             type:'rank',   thresh:4},
  {id:'rank_8',     emoji:'👑', label:'Eternal Champion',  desc:'Reach Eternal rank (rank 8)',   type:'rank',   thresh:8},
];

function getBadgeProgress(b) {
  // Returns {current, max, pct}
  const unique = G.collection.length;
  switch(b.type) {
    case 'coins':  return {current: G.allTimeCoins,  max: b.thresh};
    case 'caught': return {current: unique,           max: b.thresh};
    case 'arena':  return {current: G.arenaWins||0,  max: b.thresh};
    case 'rank':   return {current: G.starRank,      max: b.thresh};
    default:       return {current: 0, max: b.thresh};
  }
}

function renderBadgesPanel(){
  const panel=$('shopPanel-badges'); if(!panel) return;

  const unlocked = new Set(G.badges||[]);
  // Also treat rank badges as unlocked based on starRank
  if(G.starRank>=1) unlocked.add('rank_1');
  if(G.starRank>=4) unlocked.add('rank_4');
  if(G.starRank>=8) unlocked.add('rank_8');

  const total=BADGE_DEFS.length, done=BADGE_DEFS.filter(b=>unlocked.has(b.id)).length;

  let html=`<div class="badges-header">
    <div class="badges-progress-text">${done} / ${total} badges earned</div>
    <div class="badges-progress-bar-bg"><div class="badges-progress-bar-fill" style="width:${Math.round(done/total*100)}%"></div></div>
  </div>`;

  // Group: unlocked first, then locked
  const sortedDefs=[...BADGE_DEFS].sort((a,b)=>{
    const au=unlocked.has(a.id), bu=unlocked.has(b.id);
    return au===bu?0:au?-1:1;
  });

  html += sortedDefs.map(b=>{
    const earned=unlocked.has(b.id);
    const prog=getBadgeProgress(b);
    const cur=Math.min(prog.current, prog.max);
    const pct=prog.max>0?Math.min(100,Math.round(cur/prog.max*100)):0;
    return `<div class="badge-card ${earned?'earned':'locked'}">
      <div class="badge-emoji">${earned?b.emoji:'🔒'}</div>
      <div class="badge-info">
        <div class="badge-name">${b.label}</div>
        <div class="badge-desc">${b.desc}</div>
        ${!earned?`<div class="badge-prog-wrap">
          <div class="badge-prog-bar-bg">
            <div class="badge-prog-bar-fill" style="width:${pct}%"></div>
          </div>
          <div class="badge-prog-label">${formatNum(cur)} / ${formatNum(prog.max)}</div>
        </div>`:''}
      </div>
      ${earned?'<div class="badge-check">✓</div>':''}
    </div>`;
  }).join('');

  panel.innerHTML=html;
}




// ══════════════════════════════════════════
//  XP SYSTEM
// ══════════════════════════════════════════
const XP_MAX_LEVEL = 70;
const XP_PER_CLICK  = 2;
const XP_PER_HATCH  = 50;
const XP_PER_SET    = 500;

// XP needed to reach level N (cumulative from 1)
// Formula: sum of floor(100 * (i-1)^2.8 * 1.15^(i-1)) for i in 2..N
function xpForLevel(n) {
  if(n <= 1) return 0;
  return Math.floor(100 * Math.pow(n-1, 2.8) * Math.pow(1.15, n-1));
}

const _xpTable = (()=>{
  // _xpTable[n] = total XP needed to BE level n
  const t = [0, 0]; // level 0 unused, level 1 = 0 total
  for(let i=2; i<=XP_MAX_LEVEL; i++) t[i] = t[i-1] + xpForLevel(i);
  return t;
})();

function xpToLevel(totalXp) {
  let lv = 1;
  for(let i=2; i<=XP_MAX_LEVEL; i++) {
    if(totalXp >= _xpTable[i]) lv = i; else break;
  }
  return Math.min(lv, XP_MAX_LEVEL);
}

function xpProgress(totalXp) {
  // Returns {level, current (XP into this level), needed (XP for next level), pct}
  const lv = xpToLevel(totalXp);
  if(lv >= XP_MAX_LEVEL) return {level:XP_MAX_LEVEL, current:0, needed:0, pct:100};
  const base   = _xpTable[lv];
  const needed = xpForLevel(lv+1);
  const current = totalXp - base;
  return {level:lv, current, needed, pct: Math.min(100, current/needed*100)};
}

let _prevCompletedSets = new Set();

function addXP(amount) {
  if(!amount || amount <= 0) return;
  const wasProg = xpProgress(G.xp);
  G.xp += amount;
  const nowProg = xpProgress(G.xp);
  G.level = nowProg.level;
  if(nowProg.level > wasProg.level) {
    toast(`⬆️ Level up! You are now Level ${nowProg.level}`, 'success');
  }
  updateXPBar();
}

function updateXPBar() {
  const prog = xpProgress(G.xp);
  const lvEl = $('xpLevel'); if(lvEl) lvEl.textContent = `Lv ${prog.level}`;
  const txtEl = $('xpBarText');
  if(txtEl) {
    if(prog.level >= XP_MAX_LEVEL) txtEl.textContent = 'MAX';
    else txtEl.textContent = `${formatNum(prog.current)} / ${formatNum(prog.needed)}`;
  }
  const fillEl = $('xpBarFill');
  if(fillEl) fillEl.style.width = prog.pct.toFixed(2)+'%';
}

function checkSetXP() {
  const comp = getCompletedSets();
  let newlyCompleted = [];
  comp.forEach(id=>{
    if(!_prevCompletedSets.has(id)) {
      addXP(XP_PER_SET);
      _prevCompletedSets.add(id);
      if(!G.completedSetIds.has(id)) {
        G.completedSetIds.add(id);
        newlyCompleted.push(id);
      }
    }
  });
  // Persist new completions to server
  if(newlyCompleted.length) {
    api('save_completed_sets',{username:G.username, sets:[...G.completedSetIds]}).catch(()=>{});
    // Find set name for toast
    newlyCompleted.forEach(id=>{
      POKEDEX_SETS.forEach(g=>g.sets.forEach(s=>{
        if(s.id===id) toast(`📖 Pokédex set complete: ${s.name}! +${s.bonus}% ${s.bonus_type==='cps_pct'?'CPS':'Click'}`, 'success');
      }));
    });
  }
}


// ══════════════════════════════════════════
//  REROLL (10 copies → 1 new pokemon)
// ══════════════════════════════════════════
const G_reroll = { selected: {} }; // pokemon_id -> qty

function openRerollModal() {
  if (G.collection.length === 0) { toast('No Pokémon to sacrifice','error'); return; }
  G_reroll.selected = {};
  renderRerollModal();
  $('rerollModal').classList.add('open');
}
function closeRerollModal() { $('rerollModal').classList.remove('open'); }

function renderRerollModal() {
  const total = Object.values(G_reroll.selected).reduce((a,b)=>a+b,0);
  const remaining = 10 - total;
  const rewards = Math.floor(total/10);
  $('rerollCount').textContent = total>=10 ? `${total} copies → ${rewards} new Pokémon` : `${total}/10 selected`;
  $('rerollCount').style.color = total>=10?'var(--green)':'var(--muted)';
  $('rerollConfirmBtn').disabled = total < 10;
  $('rerollConfirmBtn').textContent = total>=10 ? `🎲 Reroll (get ${rewards})` : '🎲 Reroll!';

  const grid = $('rerollGrid');
  const sorted = [...G.collection].sort((a,b)=>b.stack_count-a.stack_count);
  grid.innerHTML = sorted.map(p=>{
    const sel = G_reroll.selected[p.pokemon_id]||0;
    const avail = p.stack_count - sel;
    return `<div class="reroll-item ${sel>0?'reroll-selected':''}">
      <img src="${esc(p.sprite_url)}" style="width:36px;height:36px;object-fit:contain" onerror="this.style.display='none'">
      <div style="flex:1;min-width:0">
        <div style="font-size:.72rem;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(p.pokemon_name)}</div>
        <div style="font-size:.62rem;color:var(--muted)">×${p.stack_count} owned</div>
      </div>
      <div style="display:flex;align-items:center;gap:.3rem;flex-shrink:0">
        <button class="reroll-adj" onclick="rerollAdj(${p.pokemon_id},${p.stack_count-1},-1)" ${sel<=0?'disabled':''}>−</button>
        <span style="font-size:.78rem;font-weight:800;min-width:16px;text-align:center">${sel||0}</span>
        <button class="reroll-adj" onclick="rerollAdj(${p.pokemon_id},${p.stack_count-1},1)" ${avail<=0||remaining<=0?'disabled':''}>+</button>
      </div>
    </div>`;
  }).join('');
}

function rerollAdj(pokemonId, maxOwned, delta) {
  // maxOwned is already stack_count-1 (keep at least 1 copy)
  const cur = G_reroll.selected[pokemonId]||0;
  const total = Object.values(G_reroll.selected).reduce((a,b)=>a+b,0);
  const newVal = cur + delta;
  if (newVal < 0) return;
  if (newVal > maxOwned) return; // enforced: can never select all copies
  if (delta > 0 && total >= 10) return;
  if (newVal === 0) delete G_reroll.selected[pokemonId];
  else G_reroll.selected[pokemonId] = newVal;
  renderRerollModal();
}

async function confirmReroll(mode='manual') {
  const sacrifice = Object.entries(G_reroll.selected).map(([pid,qty])=>({pokemon_id:parseInt(pid),qty}));
  const total = sacrifice.reduce((a,b)=>a+b.qty,0);
  if (mode==='manual' && total < 10) { toast('Select at least 10 copies','error'); return; }
  const btn = mode==='all' ? $('rerollAllBtn') : $('rerollConfirmBtn');
  if(btn){btn.disabled=true;btn.textContent='Rerolling…';}
  try {
    const d = await api('reroll',{username:G.username, sacrifice, mode});
    const loaded = await api('load',{username:G.username});
    G.collection = (loaded.collection||[]).map(normalizeP);
    renderCollection(); renderPokedex();
    closeRerollModal();
    const newCount = d.new_count||0;
    const gotNames = (d.pokemon||[]).map(p=>p.name).join(', ');
    toast(`🎲 ${d.total_sacrificed} copies → ${d.rewards_count} Pokémon! ${newCount>0?`(${newCount} NEW 🎉)`:''}`, 'success');
    // Show first new pokemon in hatch modal
    const firstNew = (d.pokemon||[]).find(p=>p.was_new) || d.pokemon?.[0];
    if(firstNew && !G.hideHatchModal) showHatchModal({...firstNew, sprite:firstNew.sprite});
  } catch(e){ toast(e.message,'error'); }
  finally{ if(btn){btn.disabled=false;btn.textContent=mode==='all'?'⚡ Use All Copies':'🎲 Reroll!';} }
}

// ══════════════════════════════════════════
//  POKÉDEX SETS
// ══════════════════════════════════════════
const POKEDEX_SETS = [
  { gen:'Gen I — Kanto', sets:[
    {id:'s_kanto_starters',  name:'Kanto Starters',   ids:[1,2,3,4,5,6,7,8,9],       bonus_type:'cps_pct',   bonus:5,  desc:'Complete all 3 Kanto starter lines'},
    {id:'s_pikachu',         name:'Pikachu Family',   ids:[25,26],                    bonus_type:'click_pct', bonus:2,  desc:'Pikachu & Raichu'},
    {id:'s_gastly',          name:'Gastly Line',      ids:[92,93,94],                 bonus_type:'cps_pct',   bonus:3,  desc:'Gastly → Haunter → Gengar'},
    {id:'s_fossils',         name:'Fossil Trio',      ids:[138,139,140,141,142],      bonus_type:'click_pct', bonus:4,  desc:'Omanyte, Omastar, Kabuto, Kabutops, Aerodactyl'},
    {id:'s_eeveelutions',    name:'Eeveelutions',     ids:[133,134,135,136],          bonus_type:'cps_pct',   bonus:3,  desc:'Eevee + 3 original evolutions'},
    {id:'s_dratini',         name:'Dratini Line',     ids:[147,148,149],              bonus_type:'cps_pct',   bonus:5,  desc:'Dratini → Dragonair → Dragonite'},
    {id:'s_birds',           name:'Legendary Birds',  ids:[144,145,146],              bonus_type:'cps_pct',   bonus:8,  desc:'Articuno, Zapdos, Moltres'},
    {id:'s_mewtwo',          name:'Psychic Duo',      ids:[150,151],                  bonus_type:'cps_pct',   bonus:10, desc:'Mewtwo & Mew'},
  ]},
  { gen:'Gen II — Johto', sets:[
    {id:'s_johto_starters',  name:'Johto Starters',   ids:[152,153,154,155,156,157,158,159,160], bonus_type:'cps_pct', bonus:5, desc:'All 3 Johto starter lines'},
    {id:'s_togepi',          name:'Togepi Line',      ids:[175,176],                  bonus_type:'click_pct', bonus:2,  desc:'Togepi & Togetic'},
    {id:'s_marill',          name:'Marill Line',      ids:[183,184],                  bonus_type:'click_pct', bonus:2,  desc:'Marill & Azumarill'},
    {id:'s_houndour',        name:'Houndour Line',    ids:[228,229],                  bonus_type:'cps_pct',   bonus:3,  desc:'Houndour & Houndoom'},
    {id:'s_baby',            name:'Baby Pokémon',     ids:[172,173,174,236,238,239,240], bonus_type:'click_pct', bonus:3, desc:'Baby Pokémon introduced in Gen 2'},
    {id:'s_beasts',          name:'Legendary Beasts', ids:[243,244,245],              bonus_type:'cps_pct',   bonus:7,  desc:'Raikou, Entei, Suicune'},
    {id:'s_tower',           name:'Tower Duo',        ids:[249,250],                  bonus_type:'cps_pct',   bonus:8,  desc:'Lugia & Ho-Oh'},
    {id:'s_celebi',          name:'Celebi',           ids:[251],                      bonus_type:'cps_pct',   bonus:5,  desc:'The mythical forest guardian'},
  ]},
  { gen:'Gen III — Hoenn', sets:[
    {id:'s_hoenn_starters',  name:'Hoenn Starters',   ids:[252,253,254,255,256,257,258,259,260], bonus_type:'cps_pct', bonus:5, desc:'All 3 Hoenn starter lines'},
    {id:'s_ralts',           name:'Ralts Line',       ids:[280,281,282],              bonus_type:'cps_pct',   bonus:4,  desc:'Ralts → Kirlia → Gardevoir'},
    {id:'s_absol',           name:'Absol',            ids:[359],                      bonus_type:'click_pct', bonus:3,  desc:'The disaster Pokémon'},
    {id:'s_beldum',          name:'Beldum Line',       ids:[374,375,376],             bonus_type:'cps_pct',   bonus:5,  desc:'Beldum → Metang → Metagross'},
    {id:'s_regis',           name:'Regi Trio',        ids:[377,378,379],              bonus_type:'click_pct', bonus:7,  desc:'Regirock, Regice, Registeel'},
    {id:'s_latis',           name:'Lati Duo',         ids:[380,381],                  bonus_type:'cps_pct',   bonus:6,  desc:'Latias & Latios'},
    {id:'s_weather',         name:'Weather Trio',     ids:[382,383,384],              bonus_type:'cps_pct',   bonus:10, desc:'Kyogre, Groudon, Rayquaza'},
    {id:'s_mythicals3',      name:'Jirachi & Deoxys', ids:[385,386],                  bonus_type:'cps_pct',   bonus:8,  desc:'Event mythicals'},
  ]},
];

// Flat list of all set IDs a pokemon belongs to
const _pidToSets = {};
POKEDEX_SETS.forEach(g=>g.sets.forEach(s=>s.ids.forEach(pid=>{
  if(!_pidToSets[pid]) _pidToSets[pid]=[];
  _pidToSets[pid].push(s.id);
})));

function getCompletedSets() {
  const owned = new Set(G.collection.map(p=>p.pokemon_id));
  const completed = new Set(G.completedSetIds); // start with persisted completions
  POKEDEX_SETS.forEach(g=>g.sets.forEach(s=>{
    if(s.ids.every(pid=>owned.has(pid))) completed.add(s.id);
  }));
  return completed;
}

function setsBonusCpsPct() {
  const comp = getCompletedSets();
  let pct = 0;
  POKEDEX_SETS.forEach(g=>g.sets.forEach(s=>{
    if(comp.has(s.id) && s.bonus_type==='cps_pct') pct += s.bonus;
  }));
  return pct;
}

function setsBonusClickPct() {
  const comp = getCompletedSets();
  let pct = 0;
  POKEDEX_SETS.forEach(g=>g.sets.forEach(s=>{
    if(comp.has(s.id) && s.bonus_type==='click_pct') pct += s.bonus;
  }));
  return pct;
}

// Pokémon sprite URL helper (uses official artwork)
function pokeSprite(pid) {
  return `https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/other/official-artwork/${pid}.png`;
}

function renderPokedex() {
  const el = $('pokedexWidget'); if(!el) return;
  const owned = new Set(G.collection.map(p=>p.pokemon_id));
  const completed = getCompletedSets();
  const cpsPct = setsBonusCpsPct(), clickPct = setsBonusClickPct();

  let html = '';
  if(cpsPct>0||clickPct>0) {
    html += `<div class="pdx-bonus-bar">
      🎁 Active bonuses:
      ${cpsPct>0?`<span class="pdx-bonus-pill cps">+${cpsPct}% CPS</span>`:''}
      ${clickPct>0?`<span class="pdx-bonus-pill click">+${clickPct}% Click</span>`:''}
    </div>`;
  }

  POKEDEX_SETS.forEach(g=>{
    html += `<div class="pdx-gen-label">${g.gen}</div>`;
    html += g.sets.map(s=>{
      const done = completed.has(s.id);
      const have = s.ids.filter(pid=>owned.has(pid)).length;
      const pct  = Math.round(have/s.ids.length*100);
      return `<div class="pdx-set ${done?'pdx-done':''}">
        <div class="pdx-set-header">
          <div>
            <span class="pdx-set-name">${done?'✅ ':''}${s.name}</span>
            <span class="pdx-set-bonus ${s.bonus_type==='cps_pct'?'cps':'click'}">+${s.bonus}% ${s.bonus_type==='cps_pct'?'CPS':'Click'}</span>
          </div>
          <span class="pdx-set-count">${have}/${s.ids.length}</span>
        </div>
        ${!done?`<div class="pdx-prog-bg"><div class="pdx-prog-fill" style="width:${pct}%"></div></div>`:''}
        <div class="pdx-set-desc">${s.desc}</div>
        <div class="pdx-sprites">
          ${s.ids.map(pid=>{
            const isOwned = owned.has(pid);
            return `<div class="pdx-sprite-wrap ${isOwned?'owned':'unowned'}" title="${isOwned?'#'+pid:'???'}">
              <img src="${pokeSprite(pid)}" loading="lazy" onerror="this.style.display='none'">
            </div>`;
          }).join('')}
        </div>
      </div>`;
    }).join('');
  });

  el.innerHTML = html;
}

// ══════════════════════════════════════════
//  INVENTORY
// ══════════════════════════════════════════
const ITEM_DEFS = {
  rare_candy: {
    name: 'Rare Candy',
    emoji: '🍬',
    desc: 'Feed to a Pokémon to boost its base XP by +2% permanently.',
  },
  great_ball: {
    name: 'Great Ball',
    emoji: '🔵',
    desc: 'Hatch with 3× base XP. Hatch speed ÷5 while active.',
  },
};

function renderInventory() {
  // Update compact strip (always visible at top of right column)
  const strip = $('invStripItems');
  if(strip) {
    const items = Object.entries(G.inventory).filter(([,q])=>q>0);
    strip.innerHTML = !items.length
      ? '<span style="color:var(--muted);font-size:0.72rem">Empty</span>'
      : items.map(([id,qty])=>{
          const def = ITEM_DEFS[id]||{emoji:'📦',name:id};
          const canUse = id==='rare_candy';
          const isGB  = id==='great_ball';
          const gbOn  = isGB && G.useGreatBall;
          return `<div class="inv-strip-item ${canUse||isGB?'inv-strip-item-usable':''} ${gbOn?'inv-strip-gb-active':''}"
            title="${canUse?'Click Use to apply to a Pokémon':isGB?'Toggle Great Ball (3× XP, ÷5 hatch speed)':def.name}"
            onclick="${canUse?`openUseItemModal('${id}')`:''}"" style="${canUse||isGB?'cursor:pointer':'cursor:default'}">
            <span>${def.emoji}</span>
            <span class="inv-strip-qty">×${qty}</span>
            ${canUse?`<span class="inv-strip-use">Use ›</span>`:''}

          </div>`;
        }).join('');
  }
  const grid = $('inventoryGrid');
  if (!grid) return;
  const items = Object.entries(G.inventory).filter(([,qty])=>qty>0);
  if (!items.length) {
    grid.innerHTML = '<div class="inv-empty">🎒 No items yet.<br><small>Keep clicking — you might find something!</small></div>';
    return;
  }
  grid.innerHTML = items.map(([id, qty]) => {
    const def = ITEM_DEFS[id] || {name:id, emoji:'📦', desc:''};
    return `<div class="inv-item">
      <div class="inv-emoji">${def.emoji}</div>
      <div class="inv-info">
        <div class="inv-name">${def.name}</div>
        <div class="inv-desc">${def.desc}</div>
      </div>
      <div class="inv-qty-wrap">
        <div class="inv-qty">×${qty}</div>
        ${id==='rare_candy'&&G.collection.length?`<button class="btn btn-use" onclick="openUseItemModal('${id}')">Use</button>`:''}
      </div>
    </div>`;
  }).join('');
}

let _useItemId = null;

function openUseItemModal(itemId) {
  _useItemId = itemId;
  const def = ITEM_DEFS[itemId] || {name:itemId, emoji:'📦'};
  $('useItemTitle').textContent = `Use ${def.emoji} ${def.name}`;
  $('useItemDesc').textContent  = def.desc;
  const sorted = [...G.collection].sort((a,b)=>b.base_experience-a.base_experience);
  $('useItemPokePicker').innerHTML = sorted.map(p=>
    `<option value="${p.pokemon_id}">${esc(p.pokemon_name)} — XP: ${p.base_experience}</option>`
  ).join('');
  // Reset qty to 1
  const qtyEl = $('useItemQty');
  if(qtyEl){ qtyEl.value=1; qtyEl.max = G.inventory[itemId]||1; }
  updateUseItemPreview();
  $('useItemModal').classList.add('open');
}

function adjustCandyQty(delta) {
  const el = $('useItemQty'); if(!el) return;
  const max = parseInt(el.max)||1;
  el.value = Math.max(1, Math.min(max, (parseInt(el.value)||1) + delta));
  updateUseItemPreview();
}

function setMaxCandyQty() {
  const el = $('useItemQty'); if(!el) return;
  el.value = parseInt(el.max)||1;
  updateUseItemPreview();
}

function updateUseItemPreview() {
  const preview = $('useItemPreview'); if(!preview) return;
  const pid = parseInt($('useItemPokePicker')?.value);
  const qty = Math.max(1, parseInt($('useItemQty')?.value)||1);
  const poke = G.collection.find(p=>p.pokemon_id===pid);
  if(!poke){ preview.style.display='none'; return; }
  // Simulate: each candy adds 2% of current XP, compounding
  let xp = poke.base_experience;
  for(let i=0; i<qty; i++) xp += Math.max(1, Math.round(xp * 0.02));
  const totalBoost = xp - poke.base_experience;
  const oldCps = (poke.base_experience * poke.stack_count / 1000).toFixed(3);
  const newCps = (xp * poke.stack_count / 1000).toFixed(3);
  preview.style.display = '';
  preview.innerHTML = `
    <div style="display:flex;justify-content:space-between;margin-bottom:0.25rem">
      <span>Base XP</span><span><strong>${poke.base_experience}</strong> → <strong style="color:var(--green)">${xp}</strong> (+${totalBoost})</span>
    </div>
    <div style="display:flex;justify-content:space-between">
      <span>CPS contribution</span><span><strong>${oldCps}</strong> → <strong style="color:var(--green)">${newCps}</strong>/s</span>
    </div>`;
}

function closeUseItemModal() { $('useItemModal').classList.remove('open'); _useItemId=null; }

async function confirmUseItem() {
  if (!_useItemId) return;
  const pid = parseInt($('useItemPokePicker').value);
  const qty = Math.max(1, Math.min(parseInt($('useItemQty')?.value)||1, G.inventory[_useItemId]||1));
  if (!pid) return;
  const btn = $('useItemConfirmBtn');
  if (btn) { btn.disabled=true; btn.textContent=`Using ${qty}…`; }
  try {
    const d = await api('use_item',{username:G.username,item_id:_useItemId,pokemon_id:pid,qty});
    G.collection.forEach(p=>{ if(p.pokemon_id==pid) p.base_experience=d.new_xp; });
    G.inventory[_useItemId] = d.remaining_items;
    if (G.inventory[_useItemId] <= 0) delete G.inventory[_useItemId];
    renderCollection();
    renderInventory();
    toast(`🍬 ×${qty} fed! +${d.boost} XP (${d.old_xp} → ${d.new_xp})`, 'success');
    closeUseItemModal();
  } catch(e) {
    toast('Failed: '+e.message, 'error');
  } finally {
    if (btn) { btn.disabled=false; btn.textContent='✅ Use Candy'; }
  }
}

// ══════════════════════════════════════════
//  GUILD SYSTEM
// ══════════════════════════════════════════
const G_guild = { id:0, name:'', level:0, cps_pct:0, click_pct:0, in_guild:false, role:'' };

function applyGuildBonus(d) {
  if (!d) return;
  G_guild.cps_pct   = d.cps_pct   || 0;
  G_guild.click_pct = d.click_pct || 0;
  G_guild.in_guild  = d.in_guild  || false;
  G_guild.level     = d.level     || 0;
  G_guild.role      = d.role      || '';
  if (d.guild) G_guild.id = parseInt(d.guild.id) || 0;
}

// Patch totalCPS and totalCPC to include guild bonus
function totalCPS() {
  const base = pokeCPS() + G.cpsBonus;
  const setMult   = 1 + setsBonusCpsPct()/100;
  const guildMult = 1 + G_guild.cps_pct/100;
  return +(base * setMult * guildMult).toFixed(3);
}
function totalCPC() {
  const setMult   = 1 + setsBonusClickPct()/100;
  const guildMult = 1 + G_guild.click_pct/100;
  return Math.max(1, Math.round(G.cpc * setMult * guildMult));
}

async function renderGuildPanelFull() {
  const panel = $('shopPanel-guild'); if (!panel) return;
  panel.innerHTML = '<div style="color:var(--muted);font-size:.8rem;text-align:center;padding:1rem">Loading…</div>';
  try {
    const guilds = await api('guild_list', {});
    let myGuildInfo = null;
    if (G_guild.in_guild && G_guild.id) {
      try { myGuildInfo = await api('guild_info', {guild_id:G_guild.id, username:G.username}); } catch(e){}
    }
    _renderGuildUI(guilds, myGuildInfo?.guild || null, myGuildInfo);
  } catch(e) {
    panel.innerHTML = `<div style="color:var(--red);padding:1rem;font-size:.8rem">Error: ${esc(e.message)}</div>`;
  }
}

function _renderGuildUI(guilds, myGuild, myGuildInfo) {
  const panel = $('shopPanel-guild'); if (!panel) return;
  let html = '';

  if (myGuild) {
    const lv = parseInt(myGuild.level)||1;
    const xpNeeded = Math.floor(10000 * Math.pow(2.8, lv - 1));
    const xpPct = Math.min(100, Math.round((parseInt(myGuild.guild_xp)||0) / xpNeeded * 100));
    const canEdit = G_guild.role === 'leader' || G_guild.role === 'officer';
    const isOpen  = parseInt(myGuild.is_open ?? 1);

    html += `<div class="guild-my-card">
      <div class="guild-my-header">
        <span class="guild-tag">[${esc(myGuild.tag)}]</span>
        <span class="guild-name">${esc(myGuild.name)}</span>
        <span class="guild-lv">Lv ${lv}</span>
      </div>
      <div class="guild-bonus-row">
        <span class="guild-bonus-pill cps">+${lv*2}% CPS</span>
        <span class="guild-bonus-pill click">+${lv}% Click</span>
        <span style="font-size:.68rem;color:var(--muted)">🪙 Pool: ${formatNum(myGuild.coin_pool)}</span>
      </div>
      <div class="guild-xp-wrap">
        <div class="guild-xp-bar"><div class="guild-xp-fill" style="width:${xpPct}%"></div></div>
        <div style="font-size:.65rem;color:var(--muted)">${formatNum(myGuild.guild_xp)} / ${formatNum(xpNeeded)} XP → Lv ${Math.min(10,lv+1)}</div>
      </div>`;

    if (myGuildInfo?.members) {
      html += `<div style="margin-top:.5rem;font-size:.72rem;color:var(--muted);font-weight:700;text-transform:uppercase">Members (${myGuildInfo.members.length}/10)</div>
      <div class="guild-members-list">${myGuildInfo.members.map(m=>`
        <div class="guild-member-row">
          <div class="dot ${(parseInt(m.secs_ago)||999)<=45?'dot-on':'dot-off'}" style="width:6px;height:6px"></div>
          <span style="font-size:.78rem;font-weight:700">${esc(m.username)}</span>
          <span style="font-size:.65rem;color:var(--muted)">${m.role==='leader'?'👑':m.role==='officer'?'⚔️':''}</span>
          <span style="font-size:.65rem;color:var(--muted);margin-left:auto">⭐${m.star_rank}</span>
        </div>`).join('')}
      </div>`;
    }

    html += `<div class="guild-actions">
      <div style="display:flex;gap:.4rem;align-items:center;flex-wrap:wrap;margin-bottom:.5rem">
        <label style="font-size:.72rem;color:var(--muted)">Donate:</label>
        <input class="fi" id="donateAmt" type="number" min="100" value="1000" style="width:90px;background:var(--surf2);border:1px solid var(--border);border-radius:7px;color:var(--text);padding:.3rem .5rem;font-size:.8rem;outline:none">
        <button class="btn bg" style="font-size:.75rem;padding:.3rem .65rem" onclick="guildDonate()">💰 Donate</button>
        <button class="btn br" style="font-size:.72rem;padding:.3rem .55rem;margin-left:auto" onclick="guildLeave()">Leave</button>
      </div>
      ${canEdit ? `<details>
        <summary style="font-size:.72rem;color:var(--muted);cursor:pointer;user-select:none;font-weight:700;padding:.2rem 0">⚙️ Guild Settings</summary>
        <div style="margin-top:.5rem;display:flex;flex-direction:column;gap:.4rem">
          <label class="guild-setting-row">
            <span style="font-size:.75rem">Open to new members</span>
            <input type="checkbox" id="guildIsOpen" ${isOpen?'checked':''} style="width:16px;height:16px;accent-color:var(--yellow)">
          </label>
          <div>
            <div style="font-size:.7rem;color:var(--muted);margin-bottom:.2rem">Description</div>
            <input class="guild-input" id="guildDescEdit" type="text" maxlength="200" value="${esc(myGuild.description||'')}" placeholder="Guild description…" style="margin-bottom:0">
          </div>
          <div>
            <div style="font-size:.7rem;color:var(--muted);margin-bottom:.2rem">Guild name</div>
            <input class="guild-input" id="guildNameEdit" type="text" maxlength="50" value="${esc(myGuild.name||'')}" placeholder="Guild name…" style="margin-bottom:0">
          </div>
          <button class="btn by" style="font-size:.75rem;padding:.35rem .7rem;align-self:flex-start" onclick="saveGuildSettings(${myGuild.id})">💾 Save Settings</button>
        </div>
      </details>` : ''}
    </div>
    </div>`;
  } else {
    html += `<div class="guild-create-form">
      <div style="font-size:.82rem;font-weight:800;margin-bottom:.5rem">⚔️ Create Guild</div>
      <div style="font-size:.72rem;color:var(--muted);margin-bottom:.65rem">Costs 🪙10,000. Guilds give CPS & click bonuses to all members.</div>
      <div style="display:flex;flex-direction:column;gap:.45rem">
        <input class="guild-input" id="guildNameInput" type="text" maxlength="50" placeholder="Guild name (3-50 chars)">
        <input class="guild-input" id="guildTagInput" type="text" maxlength="6" placeholder="Tag e.g. EPIC (2-6 chars)">
        <input class="guild-input" id="guildDescInput" type="text" maxlength="200" placeholder="Description (optional)">
        <button class="btn by" onclick="guildCreate()">⚔️ Create (10,000 🪙)</button>
      </div>
    </div><hr style="border:none;border-top:1px solid var(--border);margin:.75rem 0">`;
  }

  html += `<div style="font-size:.72rem;color:var(--muted);font-weight:700;text-transform:uppercase;margin-bottom:.4rem">🌍 All Guilds</div>`;
  html += guilds.map(g => {
    const isMyGuild = myGuild && parseInt(myGuild.id) === parseInt(g.id);
    const gOpen = parseInt(g.is_open ?? 1);
    return `<div class="guild-list-row ${isMyGuild?'guild-list-row-mine':''}">
      <span class="guild-tag" style="font-size:.72rem">[${esc(g.tag)}]</span>
      <span style="font-size:.82rem;font-weight:700;flex:1">${esc(g.name)}</span>
      <span style="font-size:.68rem;color:var(--muted)">${g.level?'Lv'+g.level:''} · ${g.member_count||0}/10</span>
      <span style="font-size:.65rem">${gOpen?'🔓':'🔒'}</span>
      ${!myGuild&&gOpen&&parseInt(g.member_count)<10?`<button class="btn bg" style="font-size:.7rem;padding:.25rem .55rem" onclick="guildJoin(${g.id})">Join</button>`:''}
    </div>`;
  }).join('') || '<div style="color:var(--muted);font-size:.78rem">No guilds yet — be the first!</div>';

  panel.innerHTML = html;
}

async function guildCreate() {
  const name = $('guildNameInput')?.value.trim();
  const tag  = $('guildTagInput')?.value.trim();
  const desc = $('guildDescInput')?.value.trim();
  if (!name||name.length<3) { toast('Guild name must be 3+ chars','error'); return; }
  if (!tag||tag.length<2)   { toast('Tag must be 2-6 chars','error'); return; }
  try {
    await saveProgress();
    const d = await api('guild_create',{username:G.username,name,tag,description:desc||''});
    toast('⚔️ Guild created!','success');
    // Reload guild bonus to get guild id
    const ld = await api('load',{username:G.username});
    if (ld.guild_bonus) applyGuildBonus(ld.guild_bonus);
    renderGuildPanelFull();
  } catch(e){ toast(e.message,'error'); }
}

async function guildJoin(guildId) {
  try {
    await api('guild_join',{username:G.username,guild_id:guildId});
    toast('⚔️ Joined guild!','success');
    const ld = await api('load',{username:G.username});
    if (ld.guild_bonus) applyGuildBonus(ld.guild_bonus);
    renderGuildPanelFull();
  } catch(e){ toast(e.message,'error'); }
}

async function guildLeave() {
  if (!confirm('Leave your guild?')) return;
  try {
    await api('guild_leave',{username:G.username});
    G_guild.in_guild=false; G_guild.cps_pct=0; G_guild.click_pct=0; G_guild.id=0;
    toast('Left guild','info');
    renderGuildPanelFull();
  } catch(e){ toast(e.message,'error'); }
}

async function guildDonate() {
  const amt = parseInt($('donateAmt')?.value||0);
  if (amt<100){ toast('Minimum donation is 100 coins','error'); return; }
  try {
    await saveProgress();
    const d = await api('guild_donate',{username:G.username,amount:amt});
    if (d.leveled_up) toast(`🎉 Guild leveled up to Lv ${d.new_level}!`,'success');
    else toast(`💰 Donated ${formatNum(amt)} coins to guild!`,'success');
    const ld = await api('load',{username:G.username});
    if (ld.guild_bonus) applyGuildBonus(ld.guild_bonus);
    renderGuildPanelFull();
  } catch(e){ toast(e.message,'error'); }
}

async function saveGuildSettings(guildId) {
  const isOpen = $('guildIsOpen')?.checked ? 1 : 0;
  const desc   = $('guildDescEdit')?.value?.trim() || '';
  const name   = $('guildNameEdit')?.value?.trim() || '';
  if (!guildId) { toast('Guild ID missing','error'); return; }
  try {
    await api('guild_settings',{username:G.username, guild_id:guildId, is_open:isOpen, description:desc, name});
    toast('⚙️ Guild settings saved!','success');
    renderGuildPanelFull();
  } catch(e){ toast(e.message,'error'); }
}

// ══════════════════════════════════════════
//  POKEMON FUSION
// ══════════════════════════════════════════
function getStarLevel(name) {
  if(name.startsWith('⭐⭐⭐')) return 3;
  if(name.startsWith('⭐⭐'))  return 2;
  if(name.startsWith('⭐'))    return 1;
  return 0;
}
function getStarPrefix(n){ return n>0?'⭐'.repeat(n)+' ':''; }
function getBaseName(name){ return name.replace(/^[⭐]+ /,''); }

function openFuseModal(pokemonId) {
  // Find the group with ≥3 copies (prefer highest star first, then lowest)
  const copies = G.collection.filter(p=>p.pokemon_id==pokemonId);
  if (!copies.length) return;

  // Find fuseable group (3+ copies)
  const fuseTarget = copies.find(p=>p.stack_count>=3);
  if (!fuseTarget) { toast('Need at least 3 copies of the same ⭐ level to fuse','error'); return; }

  const stars = getStarLevel(fuseTarget.pokemon_name);
  if (stars >= 3) { toast('Already at max star level (⭐⭐⭐)','error'); return; }

  const newStars  = stars + 1;
  const newExp    = Math.round(fuseTarget.base_experience * 4.5);
  const baseName  = getBaseName(fuseTarget.pokemon_name);
  const newName   = getStarPrefix(newStars) + baseName;
  const cost      = fuseTarget.base_experience * 50 * (stars + 1);
  const oldCPS    = (fuseTarget.base_experience * fuseTarget.stack_count / 1000).toFixed(3);
  const newCPS    = (newExp * (fuseTarget.stack_count - 2) / 1000).toFixed(3);

  $('fuseModalTitle').textContent = `Fuse → ${newName}`;
  $('fuseModalSprite').src = fuseTarget.sprite_url||'';
  $('fuseModalInfo').innerHTML = `
    <div class="fuse-info-row"><span>Current level</span><strong>${stars===0?'Base':('⭐'.repeat(stars))}</strong></div>
    <div class="fuse-info-row"><span>Copies needed</span><strong>×3 (you have ×${fuseTarget.stack_count})</strong></div>
    <div class="fuse-info-row"><span>Cost</span><strong style="color:var(--yellow)">🪙${formatNum(cost)}</strong></div>
    <div class="fuse-info-row"><span>Base XP</span><strong>${fuseTarget.base_experience} → <span style="color:var(--green)">${newExp}</span></strong></div>
    <div class="fuse-info-row"><span>Result</span><strong style="color:#fbbf24">${esc(newName)}</strong></div>
    <div class="fuse-info-row"><span>CPS</span><strong>${oldCPS} → <span style="color:var(--green)">${newCPS}</span>/s</strong></div>
    <div style="font-size:.65rem;color:var(--muted);margin-top:.35rem">3 copies consumed → 1 ×${newStars}⭐ copy. Stack to 3★ = 27 base copies.</div>`;
  $('fuseConfirmBtn').onclick = ()=>confirmFuse(pokemonId, cost);
  $('fuseModal').classList.add('open');
}
function closeFuseModal(){ $('fuseModal').classList.remove('open'); }

async function confirmFuse(pokemonId, cost) {
  if (cost > G.coins){ toast('Not enough coins','error'); return; }
  const btn=$('fuseConfirmBtn'); if(btn){btn.disabled=true;btn.textContent='Fusing…';}
  try {
    await saveProgress();
    const d = await api('fuse_pokemon',{username:G.username,pokemon_id:pokemonId});
    // Reload full collection to reflect server state accurately
    const loaded = await api('load',{username:G.username});
    G.collection = (loaded.collection||[]).map(normalizeP);
    G.coins = parseFloat(loaded.user.total_coins)||G.coins-d.cost;
    renderCollection(); renderPokedex(); updateHUD();
    toast(`${'⭐'.repeat(d.stars)} Fusion! ${d.new_name} — XP: ${d.new_exp}`, 'success');
    closeFuseModal();
  } catch(e){ toast(e.message,'error'); }
  finally{ if(btn){btn.disabled=false;btn.textContent='✨ Fuse';} }
}

// ══════════════════════════════════════════
//  WORLD BOSS
// ══════════════════════════════════════════
let _bossRefreshTimer = null;

async function renderBossPanel() {
  const panel=$('shopPanel-boss'); if(!panel) return;
  try {
    const d = await api('boss_status',{username:G.username});
    if (!d.boss) {
      const secs = d.seconds_until||0;
      const mins = Math.floor(secs/60), s2=secs%60;
      panel.innerHTML=`<div style="text-align:center;padding:2rem 1rem">
        <div style="font-size:2rem;margin-bottom:.5rem">😴</div>
        <div style="font-family:'Fredoka One',cursive;font-size:1rem;color:var(--yellow)">Boss defeated!</div>
        <div style="font-size:.78rem;color:var(--muted);margin-top:.4rem">Next boss in <strong style="color:var(--text)">${mins}m ${s2}s</strong></div>
      </div>`;
    } else {
      const b = d.boss;
      const pct = Math.max(0,Math.round(b.current_hp/b.max_hp*100));
      const myDmgPct = b.max_hp>0?Math.round((d.my_damage||0)/b.max_hp*100):0;
      panel.innerHTML=`
        <div class="boss-card">
          <img class="boss-sprite" src="${esc(b.sprite_url)}" onerror="this.style.display='none'">
          <div class="boss-name">⚡ ${esc(b.pokemon_name)}</div>
          <div class="boss-hp-wrap">
            <div class="boss-hp-bar"><div class="boss-hp-fill" style="width:${pct}%;background:${pct>50?'var(--green)':pct>20?'var(--yellow)':'var(--red)'}"></div></div>
            <div class="boss-hp-text">${formatNum(b.current_hp)} / ${formatNum(b.max_hp)} HP</div>
          </div>
          ${d.my_damage?`<div style="font-size:.72rem;color:var(--blue);margin-bottom:.4rem">Your damage: ${formatNum(d.my_damage)} (${myDmgPct}%)</div>`:''}
          <button class="btn boss-hit-btn" onclick="bossHit()" id="bossHitBtn">⚔️ Attack! (costs 20% hatch)</button>
          <div style="font-size:.68rem;color:var(--muted);margin-top:.3rem">Damage = your CPS × 10. Rewards on kill!</div>
        </div>
        ${d.contributors?.length?`<div style="margin-top:.75rem">
          <div style="font-size:.68rem;color:var(--muted);font-weight:700;text-transform:uppercase;margin-bottom:.3rem">Top Attackers</div>
          ${d.contributors.map((c,i)=>`<div style="display:flex;gap:.5rem;align-items:center;padding:.25rem 0;font-size:.75rem">
            <span style="color:var(--muted);width:16px">${i+1}</span>
            <span style="flex:1;font-weight:700">${esc(c.username)}</span>
            <span style="color:var(--yellow)">${formatNum(c.total_dmg)}</span>
          </div>`).join('')}
        </div>`:''}`;
    }
  } catch(e){
    panel.innerHTML=`<div style="color:var(--red);padding:1rem;font-size:.8rem">Error loading boss: ${esc(e.message)}</div>`;
  }
}

async function bossHit() {
  if (G.hatch < HATCH_MAX*0.20) { toast('Need at least 20% hatch progress to attack!','error'); return; }
  const btn=$('bossHitBtn'); if(btn){btn.disabled=true;btn.textContent='Attacking…';}
  G.hatch = Math.max(0, G.hatch - HATCH_MAX*0.20);
  updateHUD();
  try {
    const d = await api('boss_hit',{username:G.username, cps:totalCPS()});
    if (d.killed) {
      toast(`💀 Boss defeated! You dealt ${formatNum(d.my_total_damage)} damage!`,'success');
      if (d.rewards?.coins) setTimeout(()=>toast(`🎁 Reward: 🪙${formatNum(d.rewards.coins)} + ⬆️${formatNum(d.rewards.xp)} XP`,'success'),800);
      addXP(d.rewards?.xp||100);
    } else {
      toast(`⚔️ Hit for ${formatNum(d.damage)} damage! Boss HP: ${formatNum(d.boss_hp_left)}`,'info');
    }
    renderBossPanel();
  } catch(e){
    if (e.message.includes('cooldown')) { toast('Wait a moment…','info'); }
    else toast(e.message,'error');
    if(btn){btn.disabled=false;btn.textContent='⚔️ Attack!';}
  }
}


// ══════════════════════════════════════════
//  LEADERBOARD
// ══════════════════════════════════════════
async function loadLeaderboard(){
  try {
    const rows=await api('leaderboard',{});
    const medals=['gold','silver','bronze'];
    $('leaderboardList').innerHTML=rows.map((r,i)=>{
      const stars='⭐'.repeat(parseInt(r.star_rank)||0);
      const badges=(r.badges?JSON.parse(r.badges):[]).map(b=>({coins_1k:'💵',coins_10k:'💰',coins_100k:'🤑',coins_1m:'💎',coins_10m:'🚀',caught_10:'🎯',caught_50:'🏆',caught_100:'👑',arena_10:'⚔️'}[b]||'')).join('');
      const isMe=r.username===G.username;
      const onlineDot=r.is_online?'<span class="lb-online-dot" title="Online"></span>':'<span class="lb-offline-dot" title="Offline"></span>';
      return `<div class="lb-row ${isMe?'lb-me':''}" onclick="viewUserCollection('${esc(r.username)}')">
        <div class="lb-rank ${medals[i]||''}">${i<3?['🥇','🥈','🥉'][i]:i+1}</div>
        <div class="lb-name">${onlineDot}${esc(r.username)}${stars?`<span class="lb-stars">${stars}</span>`:''}${isMe?'<span class="lb-you">YOU</span>':''}${badges?`<span class="lb-badges">${badges}</span>`:''}</div>
        <div class="lb-caught">🎯${r.unique_caught}</div>
        <div class="lb-coins">🪙${formatNum(parseFloat(r.total_coins||0))}</div>
      </div>`;
    }).join('');
  } catch(e){}
}
async function viewUserCollection(username){
  $('ucModalTitle').textContent=`${username}'s Collection`;
  $('ucGrid').innerHTML='<div class="pm-loading">Loading…</div>';
  $('userCollModal').classList.add('open');
  try {
    const col=await api('collection_public',{username});
    if(!col.length){ $('ucGrid').innerHTML='<div class="collection-empty">No Pokémon yet!</div>'; return; }
    const total=col.reduce((s,p)=>s+(parseInt(p.stack_count)||1),0);
    $('ucMeta').textContent=`${col.length} unique · ${total} total`;
    $('ucGrid').innerHTML=col.map(p=>`<div class="poke-thumb"><img src="${esc(p.sprite_url||'')}" alt="${esc(p.pokemon_name||'')}" loading="lazy" onerror="this.src='https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/0.png'">${(parseInt(p.stack_count)||1)>1?`<div class="stack-badge">×${p.stack_count}</div>`:''}<div class="poke-thumb-name">${esc(p.pokemon_name||'')}</div></div>`).join('');
  } catch(e){ $('ucGrid').innerHTML='<div class="pm-loading" style="color:var(--red)">Failed</div>'; }
}
function closeUserCollModal(){ $('userCollModal').classList.remove('open'); }

// ══════════════════════════════════════════
//  GAME LOOPS
// ══════════════════════════════════════════

// ══════════════════════════════════════════
//  ARENA
// ══════════════════════════════════════════

async function renderArenaPanel() {
  const panel = $('arenaPanel'); if (!panel) return;
  panel.innerHTML = '<div style="color:var(--muted);text-align:center;padding:1.5rem;font-size:.82rem">Loading arena…</div>';
  try {
    const d = await api('arena_list', {username: G.username});
    _buildArenaUI(d);
  } catch(e) {
    panel.innerHTML = `<div style="color:var(--red);padding:1rem;font-size:.82rem">Failed to load arena: ${esc(e.message)}</div>`;
  }

}

function _buildArenaUI(d) {
  const panel = $('arenaPanel'); if (!panel) return;
  const open   = d.open   || [];
  const recent = d.recent || [];
  const myLobby = d.my_lobby;
  let html = '';

  // ── CREATE / MY LOBBY ──
  if (myLobby && myLobby.status === 'waiting') {
    html += `<div class="arena-section">
      <div class="arena-sec-label">⚔️ Your Open Lobby</div>
      <div class="arena-lobby-card mine">
        <img class="arena-sprite" src="${esc(myLobby.creator_sprite)}" onerror="this.style.display='none'">
        <div class="arena-lobby-info">
          <div class="arena-poke-name">${esc(myLobby.creator_pokemon_name)}</div>
          <div class="arena-stats-row">
            <span title="HP (battle HP = ×3)">❤️${myLobby.creator_hp*3}</span>
            <span title="Atk">⚔️${myLobby.creator_attack}</span>
            <span title="Def">🛡️${myLobby.creator_defense}</span>
            <span title="Spd">💨${myLobby.creator_speed}</span>
          </div>
          ${myLobby.wager>0 ? `<div class="arena-wager">🪙 Wager: ${formatNum(myLobby.wager)}</div>` : '<div class="arena-wager">No wager</div>'}
          <div style="font-size:.68rem;color:var(--muted);margin-top:.25rem">Waiting for challenger…</div>
        </div>
        <button class="btn arena-btn-cancel" onclick="arenaCancel(${myLobby.id})">Cancel</button>
      </div>
    </div>`;
  } else {
    html += `<div class="arena-section">
      <div class="arena-sec-label">⚔️ Create Lobby</div>
      <div class="arena-create-form" id="arenaCreateForm">
        ${!G.collection.length ? '<div style="color:var(--muted);font-size:.8rem">Catch some Pokémon first!</div>' : `
        <div style="display:flex;flex-direction:column;gap:.55rem">
          <div>
            <label class="arena-label">Your Fighter</label>
            <select class="input" id="arenaPickPoke" style="font-size:.8rem;padding:.4rem .6rem" onchange="updateArenaPreview()">
              ${[...G.collection].sort((a,b)=>b.base_experience-a.base_experience).map(p=>
                `<option value="${p.pokemon_id}">${esc(p.pokemon_name)} — XP:${p.base_experience}</option>`
              ).join('')}
            </select>
          </div>
          <div id="arenaStatPreview" class="arena-stat-preview"></div>
          <div>
            <label class="arena-label">Coin Wager <span style="color:var(--muted);font-weight:400">(optional, 0 = no wager)</span></label>
            <input class="input" id="arenaWager" type="number" min="0" value="0" style="font-size:.82rem;padding:.4rem .6rem;width:140px">
          </div>
          <button class="btn arena-btn-create" onclick="arenaCreate()">⚔️ Create Lobby</button>
        </div>`}
      </div>
    </div>`;
    // Trigger preview
    setTimeout(updateArenaPreview, 50);
  }

  // ── OPEN LOBBIES ──
  const others = open.filter(l => l.creator !== G.username);
  html += `<div class="arena-section">
    <div class="arena-sec-label">🔓 Open Lobbies <span style="font-size:.68rem;color:var(--muted);font-weight:400">(${others.length})</span></div>`;
  if (!others.length) {
    html += '<div style="color:var(--muted);font-size:.8rem;padding:.5rem 0">No open lobbies. Create one!</div>';
  } else {
    html += others.map(l => `
      <div class="arena-lobby-card">
        <div class="arena-mystery-ball" title="Pokémon hidden until battle!">?</div>
        <div class="arena-lobby-info">
          <div class="arena-poke-name"><span style="color:var(--muted);font-style:italic">??? </span><span style="color:var(--muted);font-size:.7rem">by ${esc(l.creator)}</span></div>
          <div class="arena-stats-row" style="color:var(--muted);font-size:.7rem;font-style:italic">🔒 Sealed pick</div>
          ${l.wager>0 ? `<div class="arena-wager">🪙 Wager: ${formatNum(l.wager)}</div>` : '<div class="arena-wager">No wager</div>'}
        </div>
        <button class="btn arena-btn-join" onclick="arenaJoinPrompt(${l.id},${l.wager})">Join</button>
      </div>`).join('');
  }
  html += '</div>';

  // ── RECENT RESULTS ──
  if (recent.length) {
    html += `<div class="arena-section">
      <div class="arena-sec-label">📜 Recent Battles</div>
      ${recent.map(l => {
        const iWon  = l.winner === G.username;
        const iIn   = l.creator === G.username || l.challenger === G.username;
        // Store log so showBattleLog can display it
        if (l.battle_log) storeBattleLog(l.id, l.battle_log.split('\n'));
        return `<div class="arena-result-card ${iIn?(iWon?'result-win':'result-loss'):''}">
          <img class="arena-sprite-sm" src="${esc(l.creator_sprite)}" onerror="this.style.display='none'">
          <div class="arena-result-mid">
            <span class="arena-result-name">${esc(l.creator_pokemon_name)}</span>
            <span class="arena-result-vs">vs</span>
            <span class="arena-result-name">${esc(l.challenger_pokemon_name||'?')}</span>
          </div>
          <img class="arena-sprite-sm" src="${esc(l.challenger_sprite||'')}" onerror="this.style.display='none'">
          <div class="arena-result-winner">🏆 ${esc(l.winner||'?')}</div>
          ${l.wager>0?`<div class="arena-wager">🪙${formatNum(l.wager)}</div>`:''}
          ${iIn&&l.battle_log?`<button class="btn arena-btn-log" onclick="showBattleLog(${l.id})">📜 Log</button>`:''}
        </div>`;
      }).join('')}
    </div>`;
  }

  panel.innerHTML = html;
}

function updateArenaPreview() {
  const sel = $('arenaPickPoke'); if(!sel) return;
  const pid = parseInt(sel.value);
  const poke = G.collection.find(p=>p.pokemon_id===pid);
  const prev = $('arenaStatPreview'); if(!prev) return;
  if (!poke) { prev.innerHTML=''; return; }
  // Show derived stats (server will fetch real ones on create — this is approximate)
  const hp  = Math.max(30, Math.round(poke.base_experience * 0.4));
  const atk = Math.max(20, Math.round(poke.base_experience * 0.3));
  const def = Math.max(15, Math.round(poke.base_experience * 0.25));
  const spd = Math.max(20, Math.round(poke.base_experience * 0.3));
  prev.innerHTML = `<div class="arena-stats-row" style="margin:.25rem 0">
    <span title="HP">❤️~${hp}</span><span title="Atk">⚔️~${atk}</span><span title="Def">🛡️~${def}</span><span title="Spd">💨~${spd}</span>
    <span style="color:var(--muted);font-size:.65rem">(final stats fetched on create)</span>
  </div>`;
}

async function arenaCreate() {
  const pid    = parseInt($('arenaPickPoke')?.value||0);
  const wager  = Math.max(0, parseInt($('arenaWager')?.value||0));
  if (!pid) { toast('Pick a Pokémon','error'); return; }
  if (wager > 0 && wager > G.coins) { toast('Not enough coins for that wager','error'); return; }
  const btn = document.querySelector('.arena-btn-create');
  if (btn) { btn.disabled=true; btn.textContent='Creating…'; }
  try {
    await saveProgress(); // sync coins first
    await api('arena_create',{username:G.username, pokemon_id:pid, wager});
    toast('⚔️ Lobby created! Waiting for a challenger…','success');
    renderArenaPanel();
  } catch(e) { toast('Error: '+e.message,'error'); if(btn){btn.disabled=false;btn.textContent='⚔️ Create Lobby';} }
}

async function arenaCancel(lobbyId) {
  try {
    await api('arena_cancel',{username:G.username, lobby_id:lobbyId});
    toast('Lobby cancelled','info');
    renderArenaPanel();
  } catch(e) { toast('Error: '+e.message,'error'); }
}

let _joinLobbyId=null, _joinWager=0;
function arenaJoinPrompt(lobbyId, wager) {
  _joinLobbyId=lobbyId; _joinWager=wager;
  // Populate picker
  const sorted = [...G.collection].sort((a,b)=>b.base_experience-a.base_experience);
  $('arenaJoinPicker').innerHTML = sorted.map(p=>
    `<option value="${p.pokemon_id}">${esc(p.pokemon_name)} — XP:${p.base_experience}</option>`
  ).join('');
  $('arenaJoinWagerInfo').innerHTML = (wager>0 ? `⚠️ This battle has a 🪙${formatNum(wager)} wager. Winner takes both.<br>` : '') +
    `<span style="color:var(--muted);font-size:.75rem">🔒 Opponent's Pokémon is sealed — pick blind. Both revealed at battle start!</span>`;
  $('arenaJoinModal').classList.add('open');
}
function closeArenaJoinModal(){ $('arenaJoinModal').classList.remove('open'); _joinLobbyId=null; }

async function confirmArenaJoin() {
  const pid = parseInt($('arenaJoinPicker').value);
  if (!pid || !_joinLobbyId) return;
  if (_joinWager>0 && _joinWager>G.coins){ toast('Not enough coins for wager','error'); return; }
  const btn = $('arenaJoinConfirmBtn');
  if(btn){btn.disabled=true;btn.textContent='Fighting…';}
  try {
    await saveProgress();
    const d = await api('arena_join',{username:G.username, lobby_id:_joinLobbyId, pokemon_id:pid});
    closeArenaJoinModal();
    showBattleResult(d);
    // Reload collection + coins so wager changes are reflected
    const ld = await api('load',{username:G.username});
    G.collection = (ld.collection||[]).map(normalizeP);
    G.coins = parseFloat(ld.user.total_coins)||G.coins;
    renderCollection(); updateHUD();
    renderArenaPanel();
  } catch(e){
    toast('Error: '+e.message,'error');
    if(btn){btn.disabled=false;btn.textContent='⚔️ Fight!';}
  }
}

function renderBattleLog(lines) {
  return (lines||[]).map(l=>{
    let style='';
    if(l.includes('CRIT'))                                          style='color:#fbbf24;font-weight:700';
    else if(l.includes('Super effective'))                          style='color:#4ade80;font-weight:700';
    else if(l.includes('not very'))                                 style='color:#9ca3af';
    else if(l.includes('No effect'))                                style='color:#6b7280';
    else if(l.includes('burned')||l.includes('paralyzed')||
            l.includes('poisoned')||l.includes('frozen')||
            l.includes('hurt by')||l.includes('poison damage')||
            l.includes('thawed'))                                   style='color:#f97316';
    else if(l.startsWith('──'))                                     style='color:#374151;font-style:italic;font-size:.65rem;margin-top:.3rem';
    else if(l.includes('wins the battle'))                          style='color:var(--yellow);font-weight:800;font-size:.88rem;margin-top:.4rem';
    return `<div style="${style}">${esc(l)}</div>`;
  }).join('');
}

function showBattleResult(d) {
  const overlay = $('battleResultModal');
  const youWin  = d.you_win;
  if (d.log) storeBattleLog('last', d.log);

  $('brTitle').textContent = youWin ? '🏆 Victory!' : '💀 Defeat';
  $('brTitle').style.color = youWin ? 'var(--green)' : 'var(--red)';

  // Creator side
  $('brCreatorSprite').src = d.creator.sprite||'';
  $('brCreatorName').textContent = `${d.creator.pokemon}`;
  const cPct = d.creator.hp_max>0 ? Math.max(0,Math.round(d.creator.hp_left/d.creator.hp_max*100)) : 0;
  $('brCreatorHp').innerHTML = `
    <div style="font-size:.65rem;color:var(--muted);margin-bottom:2px">${d.creator.hp_left}/${d.creator.hp_max} HP</div>
    <div style="height:6px;background:rgba(255,255,255,.1);border-radius:3px;overflow:hidden;width:90px">
      <div style="height:100%;width:${cPct}%;background:${cPct>50?'var(--green)':cPct>20?'var(--yellow)':'var(--red)'};border-radius:3px"></div>
    </div>
    ${d.creator.type?`<div style="font-size:.6rem;color:var(--muted);margin-top:2px">${d.creator.type}</div>`:''}`;

  // Challenger side
  $('brChallengerSprite').src = d.challenger.sprite||'';
  $('brChallengerName').textContent = `${d.challenger.pokemon}`;
  const hPct = d.challenger.hp_max>0 ? Math.max(0,Math.round(d.challenger.hp_left/d.challenger.hp_max*100)) : 0;
  $('brChallengerHp').innerHTML = `
    <div style="font-size:.65rem;color:var(--muted);margin-bottom:2px">${d.challenger.hp_left}/${d.challenger.hp_max} HP</div>
    <div style="height:6px;background:rgba(255,255,255,.1);border-radius:3px;overflow:hidden;width:90px">
      <div style="height:100%;width:${hPct}%;background:${hPct>50?'var(--green)':hPct>20?'var(--yellow)':'var(--red)'};border-radius:3px"></div>
    </div>
    ${d.challenger.type?`<div style="font-size:.6rem;color:var(--muted);margin-top:2px">${d.challenger.type}</div>`:''}`;

  $('brWinner').textContent = `🏆 ${d.winner} wins! (${d.turns||'?'} turns)`;
  $('brReward').textContent = d.wager>0
    ? (youWin?`+🪙${formatNum(d.wager)} (wager)`:`-🪙${formatNum(d.wager)} (wager)`)
    : (youWin?`+🪙${formatNum(d.coin_reward)}`:'');

  $('brLog').innerHTML = renderBattleLog(d.log||[]);

  overlay.classList.add('open');
  saveProgress();
}
function closeBattleResultModal(){ $('battleResultModal').classList.remove('open'); }

// Store logs from recent list so they can be shown on demand
const _battleLogs = {};
function storeBattleLog(lobbyId, log) {
  if (log) _battleLogs[lobbyId] = log;
}
function showBattleLog(lobbyId) {
  const log = _battleLogs[lobbyId];
  if (!log || !log.length) { toast('Log not available','info'); return; }
  // Reuse battle result modal for log display
  $('brTitle').textContent = '📜 Battle Log';
  $('brTitle').style.color = 'var(--muted)';
  $('brCreatorSprite').src = ''; $('brChallengerSprite').src = '';
  $('brCreatorName').textContent = ''; $('brChallengerName').textContent = '';
  $('brCreatorHp').textContent = ''; $('brChallengerHp').textContent = '';
  $('brWinner').textContent = ''; $('brReward').textContent = '';
  $('brLog').innerHTML = renderBattleLog(log);
  $('battleResultModal').classList.add('open');
}


// ══════════════════════════════════════════
//  CHAT (persistent column — always visible)
// ══════════════════════════════════════════
let _chatLastId   = 0;
let _chatPollTimer = null;
let _allChatMsgs  = [];
let _chatAtBottom = true;

function parseUTC(ts) {
  // MySQL returns "2024-01-15 14:23:05" — replace space with T and add Z so browser treats it as UTC
  return new Date(ts.replace(' ','T')+'Z');
}
function chatTimeAgo(ts) {
  const diff = Math.floor((Date.now() - parseUTC(ts).getTime()) / 1000);
  if (diff < 5)    return 'now';
  if (diff < 60)   return diff + 's';
  if (diff < 3600) return Math.floor(diff/60) + 'm';
  if (diff < 86400) return Math.floor(diff/3600) + 'h';
  return Math.floor(diff/86400) + 'd';
}

function renderChatMessages(msgs) {
  const el = $('chatMessages'); if (!el) return;
  if (!msgs.length) {
    el.innerHTML = '<div style="color:var(--muted);text-align:center;font-size:.75rem;padding:2rem 1rem">No messages yet.<br>Say hi! 👋</div>';
    return;
  }

  let html = '', lastDate = '';
  msgs.forEach(m => {
    const d = parseUTC(m.created_at);
    const dateStr = d.toLocaleDateString(undefined,{month:'short',day:'numeric'});
    if (dateStr !== lastDate) {
      html += `<div class="chat-date-sep">${dateStr}</div>`;
      lastDate = dateStr;
    }
    const isMe = m.username === G.username;
    html += `<div class="chat-msg ${isMe?'chat-msg-me':''}">
      <div class="chat-msg-header">
        <span class="chat-msg-user ${isMe?'chat-msg-user-me':''}">${esc(m.username)}</span>
        <span class="chat-msg-time">${chatTimeAgo(m.created_at)}</span>
      </div>
      <div class="chat-msg-body">${esc(m.message)}</div>
    </div>`;
  });
  el.innerHTML = html;
}

function scrollChatBottom(force=false) {
  const el = $('chatMessages'); if (!el) return;
  if (force || _chatAtBottom) el.scrollTop = el.scrollHeight;
}

async function chatPoll() {
  clearTimeout(_chatPollTimer);
  if (!G.username) { _chatPollTimer = setTimeout(chatPoll, 3000); return; }
  try {
    const msgs = await api('chat_poll', {since_id: _chatLastId});
    if (msgs.length) {
      const el = $('chatMessages');
      if (el) _chatAtBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 50;
      _allChatMsgs = [..._allChatMsgs, ...msgs].slice(-200);
      _chatLastId  = msgs[msgs.length-1].id;
      renderChatMessages(_allChatMsgs);
      scrollChatBottom();
    }
  } catch(e) {}
  _chatPollTimer = setTimeout(chatPoll, 2500);
}

async function initChat() {
  if (!G.username) return;
  try {
    const msgs = await api('chat_poll', {since_id: 0});
    _allChatMsgs = msgs.slice(-200);
    if (msgs.length) _chatLastId = msgs[msgs.length-1].id;
    renderChatMessages(_allChatMsgs);
    scrollChatBottom(true);
  } catch(e) {}
  chatPoll(); // start continuous polling
}

async function chatSend() {
  const input = $('chatInput'); if (!input || !G.username) return;
  const msg = input.value.trim(); if (!msg) return;
  const btn = $('chatSendBtn');
  if (btn) btn.disabled = true;
  try {
    await api('chat_send', {username: G.username, message: msg});
    input.value = '';
    clearTimeout(_chatPollTimer);
    await chatPoll(); // poll immediately so message appears at once
    scrollChatBottom(true);
  } catch(e) {
    toast('Chat error: ' + e.message, 'error');
  } finally {
    if (btn) btn.disabled = false;
    input.focus();
  }
}

// ══════════════════════════════════════════
//  RIGHT PANEL TABS
// ══════════════════════════════════════════
let rightTab = 'collection';
function setRightTab(t) {
  rightTab = t;
  ['collection','pokedex'].forEach(k=>{
    const btn=$(`rightTab-${k}`), pnl=$(`rightPanel-${k}`);
    if(btn) btn.classList.toggle('active', k===t);
    if(pnl) pnl.style.display = k===t ? '' : 'none';
  });
  if(t==='pokedex') renderPokedex();
}


// ══════════════════════════════════════════
//  ONLINE PING — fires every 30s only when tab is visible
// ══════════════════════════════════════════
function startPing(){
  setInterval(()=>{
    if(document.visibilityState==='visible' && G.username) {
      api('ping',{username:G.username}).catch(()=>{});
    }
  }, 30000);
}

function startLoops(){
  setInterval(()=>{
    const cps=totalCPS();
    if(cps>0){ G.coins+=cps; G.sessionEarned+=cps; }
    if(!G.isHatching&&!G.hatchPaused&&G.hatchSpeed>0){
      const hs=Math.min(100,G.hatchSpeed);
      G.hatch=Math.min(HATCH_MAX,G.hatch+hs/100*HATCH_MAX);
      if(G.hatch>=HATCH_MAX){
        // Prioritize Great Ball auto-hatch if one is available
        if(G.inventory['great_ball']>0) triggerGreatBallHatch();
        else triggerHatch();
      }
    }
    updateHUD();
  },1000);

  // Periodic save every 5s (was 15s) — much less data loss on refresh
  setInterval(saveProgress, 5000);
  setInterval(loadLeaderboard, 12000);
  startPing();
}

// ══════════════════════════════════════════
//  OPTIONS MENU (bottom right)
// ══════════════════════════════════════════
function openResetMenu(){ $('resetMenu').classList.toggle('open'); }
function closeResetMenu(){ $('resetMenu').classList.remove('open'); }

function toggleHatchPause() {
  G.hatchPaused = !G.hatchPaused;
  const btn = $('hatchPauseBtn');
  if(btn) {
    btn.textContent = G.hatchPaused ? '▶ Resume' : '⏸ Pause';
    btn.style.color = G.hatchPaused ? 'var(--green)' : 'var(--muted)';
  }
  updateHUD();
}

function toggleHideHatch(cb) {
  G.hideHatchModal = cb.checked;
  localStorage.setItem('pkc_hideHatch', G.hideHatchModal?'1':'0');
}

async function savePassword(){
  const pw=$('setPasswordInput').value.trim();
  const pw2=$('setPasswordInput2').value.trim();
  if(pw.length<4){ toast('Password must be at least 4 characters','error'); return; }
  if(pw!==pw2){ toast('Passwords do not match','error'); return; }
  try {
    await api('set_password',{username:G.username,password:pw});
    G.hasPassword=true;
    $('setPasswordInput').value='';
    $('setPasswordInput2').value='';
    toast('✅ Password set! Your account is now protected.','success');
    // Update UI hint
    const hint=$('passwordHint');
    if(hint) hint.textContent='✅ Password is set';
    hint.style.color='var(--green)';
    closeResetMenu();
  } catch(e){ toast('Error: '+e.message,'error'); }
}

async function confirmReset(){
  const input=$('resetConfirmInput').value.trim();
  if(input!=='RESET'){ toast('Type RESET to confirm','error'); return; }
  try {
    await api('reset_account',{username:G.username,confirm:'RESET'});
    G.username = ''; // prevent saveSync from overwriting zeros on unload
    toast('Account reset. Starting fresh…','info');
    setTimeout(()=>location.reload(),1500);
  } catch(e){ toast('Reset failed: '+e.message,'error'); }
}

// ══════════════════════════════════════════
//  INIT
// ══════════════════════════════════════════
document.addEventListener('DOMContentLoaded',async ()=>{
  // Set up event listeners immediately (before async work)
  $('usernameInput').addEventListener('keydown',e=>{ if(e.key==='Enter') $('passwordInput').focus(); });
  $('passwordInput').addEventListener('keydown',e=>{ if(e.key==='Enter') startGame(); });
  // ballWrap click is handled by inline onclick in HTML
  document.addEventListener('visibilitychange',()=>{ if(document.visibilityState==='hidden') saveSync(); });
  window.addEventListener('beforeunload', saveSync);
  window.addEventListener('pagehide',     saveSync);
  ['hatchModalOverlay','pokeModal','userCollModal','acceptTradeModal'].forEach(id=>{
    const el=$(id); if(!el) return;
    el.addEventListener('click',e=>{
      if(e.target!==el) return;
      el.classList.remove('open');
      if(id==='hatchModalOverlay') G.isHatching=false;
      if(id==='pokeModal') _modalId=null;
      if(id==='acceptTradeModal') _acceptTradeId=null;
    });
  });
  document.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
      ['hatchModalOverlay','pokeModal','userCollModal','acceptTradeModal'].forEach(id=>{ const el=$(id); if(el) el.classList.remove('open'); });
      G.isHatching=false; _modalId=null; _acceptTradeId=null; closeResetMenu(); closeUseItemModal();
    } else if(e.key==='Enter' && document.activeElement===$('chatInput')) {
      chatSend(); return;
    }
  });
  document.addEventListener('click',e=>{
    const menu=$('resetMenu'),btn=$('resetBtn');
    if(menu&&!menu.contains(e.target)&&e.target!==btn) closeResetMenu();
  });


  // Try to resume existing session silently (30-day cookie)
  G.hideHatchModal = localStorage.getItem('pkc_hideHatch')==='1';
  // Sync checkbox if it exists
  const hcb=$('hideHatchCb'); if(hcb) hcb.checked=G.hideHatchModal;

  const saved=localStorage.getItem('pkc_u');
  if(saved){
    try {
      const chk=await api('check_session',{username:saved});
      if(chk.authed){
        await loadUser(saved);
        return; // skip login screen entirely
      } else {
        // Session cookie exists but is stale/wrong user — destroy it cleanly
        try { await api('logout',{}); } catch(_){}
      }
    } catch(e){}
    $('usernameInput').value=saved; // session expired — pre-fill name
  }
  $('loginScreen').style.display='flex';

});
