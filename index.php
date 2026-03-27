<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>PokéClicker</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>⚪</text></svg>">
<link rel="stylesheet" href="style.css">
<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=G-V0BY49D15M"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', 'G-V0BY49D15M');
</script>
</head>
<body>

<!-- ══════════════ LOGIN ══════════════ -->
<div id="loginScreen" style="display:none">
  <div class="login-card">
    <span class="login-ball">⚪</span>
    <h1 class="login-title">PokéClicker</h1>
    <p class="login-sub">Enter your trainer name to begin</p>
    <div style="display:flex;flex-direction:column;gap:0.75rem">
      <input class="input" id="usernameInput" type="text" placeholder="Trainer name…" maxlength="64" autocomplete="username">
      <input class="input" id="passwordInput" type="password" placeholder="Password (leave blank if new)" autocomplete="current-password">
      <p style="font-size:0.7rem;color:var(--muted);margin:0;text-align:center">New accounts don't need a password yet.<br>You can set one later in ⚙️ Options.</p>
      <button class="btn btn-yellow btn-full" onclick="startGame()">⚡ Start Adventure</button>
    </div>
  </div>
</div>

<!-- ══════════════ APP ══════════════ -->
<div id="appScreen" style="display:none">

  <header>
    <div class="header-logo">⚪ PokéClicker</div>
    <div class="header-stats">
      <div class="hstat">
        <div class="hstat-val" id="hudCoins">0</div>
        <div class="hstat-label">🪙 Coins</div>
      </div>
      <div class="hstat">
        <div class="hstat-val" id="hudCPS">0/s</div>
        <div class="hstat-label">⚡ Passive</div>
      </div>
      <div class="hstat">
        <div class="hstat-val" id="hudCPC">1</div>
        <div class="hstat-label">👆 Per Click</div>
      </div>
      <div class="hstat">
        <div class="hstat-val" id="statRank">—</div>
        <div class="hstat-label">🌟 Rank</div>
      </div>
      <div style="display:flex;align-items:center;gap:0.75rem">
        <div class="xp-bar-wrap" title="Account XP">
          <div class="xp-bar-labels">
            <span class="xp-level-badge" id="xpLevel">Lv 1</span>
            <span class="xp-bar-text" id="xpBarText">0 / 114 XP</span>
          </div>
          <div class="xp-bar-bg"><div class="xp-bar-fill" id="xpBarFill" style="width:0%"></div></div>
        </div>
        <span class="save-dot" id="saveDot" title="Auto-saving…"></span>
        <span class="username-badge" id="headerUsername" title="Trainer">trainer</span>
      </div>
    </div>
  </header>

  <div class="game-layout">

    <!-- ══ LEFT: SHOP + LEADERBOARD ══ -->
    <div class="col-left">
      <div class="card">
        <div class="card-header" style="padding-bottom:0">🛒 Shop</div>
        <div class="shop-tabs">
          <button class="shop-tab active" id="shopTab-upgrades" onclick="setShopTab('upgrades')">Upgrades</button>
          <button class="shop-tab" id="shopTab-stars"    onclick="setShopTab('stars')">⭐ Rank</button>
          <button class="shop-tab" id="shopTab-trade"    onclick="setShopTab('trade')">🔄 Trade</button>
          <button class="shop-tab" id="shopTab-badges"   onclick="setShopTab('badges')">🏅 Badges</button>
          <button class="shop-tab" id="shopTab-arena"    onclick="setShopTab('arena')">⚔️ Arena</button>
          <button class="shop-tab" id="shopTab-guild"    onclick="setShopTab('guild')">🛡️ Guild</button>
        </div>
        <div class="card-body" style="padding:0.75rem">
          <div id="shopPanel-upgrades"><div id="shopList"></div></div>
          <div id="shopPanel-stars"  style="display:none"></div>
          <div id="shopPanel-trade"  style="display:none"></div>
          <div id="shopPanel-arena"  style="display:none"><div id="arenaPanel"></div></div>
          <div id="shopPanel-badges" style="display:none"></div>
          <div id="shopPanel-guild"  style="display:none"></div>
        </div>
      </div>

      <div class="card">
        <div class="card-header" style="justify-content:space-between">
          <span>🏆 Leaderboard</span>
          <span style="font-size:0.65rem;color:var(--muted)">click row → view collection</span>
        </div>
        <div class="card-body" style="padding:0.75rem">
          <div id="leaderboardList">
            <div style="color:var(--muted);text-align:center;padding:1rem;font-size:0.82rem">Loading…</div>
          </div>
        </div>
      </div>
    </div>

    <!-- ══ CENTER: CLICKER ══ -->
    <div class="col-center">
      <div class="clicker-card">

        <div class="balls-row">
          <!-- Regular Pokéball -->
          <div class="ball-slot">
            <div id="ballWrap" class="pokeball-wrap" onclick="onBallClick(event)">
              <div class="pokeball" id="pokeball">
                <div class="pokeball-shine"></div>
              </div>
            </div>
            <div class="ball-label">Pokéball</div>
          </div>

          <!-- Great Ball (shown only when owned) -->
          <div class="ball-slot" id="greatBallSlot" style="display:none">
            <div class="pokeball-wrap greatball-wrap" id="greatBallWrap" onclick="onGreatBallClick(event)">
              <div class="greatball" id="greatball">
                <div class="greatball-stripe"></div>
                <div class="greatball-center"></div>
                <div class="pokeball-shine"></div>
              </div>
              <div class="greatball-qty" id="greatBallQty">×1</div>
            </div>
            <div class="ball-label" style="color:var(--blue)">Great Ball</div>
          </div>
        </div>

        <div style="font-size:0.78rem;color:var(--muted);margin-top:-0.75rem;text-align:center" id="ballHint">
          Click the Pokéball to earn coins &amp; hatch Pokémon!
        </div>

        <div class="click-info">
          <div class="click-stat">
            <div class="click-stat-val" id="statCoins">0</div>
            <div class="click-stat-label">🪙 Coins</div>
          </div>
          <div class="click-stat">
            <div class="click-stat-val" id="statCaught">0</div>
            <div class="click-stat-label">🎯 Unique</div>
          </div>
          <div class="click-stat">
            <div class="click-stat-val" id="statMult">—</div>
            <div class="click-stat-label">⚡ CPS</div>
          </div>
        </div>

        <div class="hatch-section">
          <div class="hatch-label">
            <span>🥚 Hatch Progress</span>
            <span style="display:flex;align-items:center;gap:0.5rem">
              <span id="hatchSpeedLabel" class="hatch-speed-label"></span>
              <span id="hatchPct">0%</span>
              <button id="hatchPauseBtn" onclick="toggleHatchPause()" title="Pause/resume auto-hatching" style="background:none;border:1px solid rgba(255,255,255,0.12);border-radius:6px;color:var(--muted);font-size:0.68rem;padding:0.15rem 0.45rem;cursor:pointer;font-family:'Nunito',sans-serif;font-weight:800;transition:color 0.15s,border-color 0.15s">⏸ Pause</button>
            </span>
          </div>
          <div class="hatch-bar-bg">
            <div class="hatch-bar-fill" id="hatchFill" style="width:0%"></div>
          </div>
        </div>

      </div>
    </div>

    <!-- ══ RIGHT: COLLECTION + POKÉDEX + INVENTORY ══ -->
    <div class="col-right">
      <div class="card right-main-card">

        <!-- ══ INVENTORY STRIP (always visible at top) ══ -->
        <div class="inv-strip" id="invStrip">
          <span class="inv-strip-label">🎒</span>
          <div id="invStripItems"><span style="color:var(--muted);font-size:0.72rem">No items</span></div>
        </div>

        <!-- ══ RIGHT TABS ══ -->
        <div class="shop-tabs right-tabs">
          <button class="shop-tab active" id="rightTab-collection" onclick="setRightTab('collection')">📦 Collection</button>
          <button class="shop-tab"        id="rightTab-pokedex"    onclick="setRightTab('pokedex')">📖 Pokédex</button>
        </div>

        <!-- COLLECTION PANEL -->
        <div id="rightPanel-collection" class="right-panel">
          <div class="coll-toolbar">
            <div style="display:flex;align-items:center;gap:0.5rem;min-width:0">
              <span style="font-family:'Fredoka One',cursive;font-size:0.9rem;color:var(--yellow)" id="collectionCount">0</span>
              <span style="font-size:0.65rem;color:var(--muted)" id="collectionTotal"></span>
            </div>
            <div style="display:flex;align-items:center;gap:0.4rem">
              <button class="sort-btn" id="multiSelectBtn" onclick="toggleMultiSelectMode()" title="Select multiple to sell">☑</button>
              <button class="sort-btn" onclick="openRerollModal()" title="Reroll: sacrifice 10 copies for 1 new Pokémon">🎲</button>
              <div class="sort-controls">
                <span style="font-size:0.65rem;color:var(--muted)">Sort:</span>
                <button class="sort-btn active" id="sort-cps"    onclick="setSort('cps')">💰</button>
                <button class="sort-btn"        id="sort-count"  onclick="setSort('count')">×N</button>
                <button class="sort-btn"        id="sort-name"   onclick="setSort('name')">A–Z</button>
                <button class="sort-btn"        id="sort-newest" onclick="setSort('newest')">New</button>
              </div>
            </div>
          </div>
          <div id="multiSelectBar" style="display:none;align-items:center;justify-content:space-between;padding:0.5rem 0.75rem;background:rgba(251,191,36,0.1);border-bottom:1px solid rgba(251,191,36,0.2);gap:0.5rem;flex-wrap:wrap">
            <span id="multiSelectInfo" style="font-size:0.78rem;color:var(--yellow);font-weight:700">Select Pokémon to sell</span>
            <div style="display:flex;gap:0.4rem">
              <button class="btn btn-ghost" style="font-size:0.72rem;padding:0.3rem 0.6rem" onclick="selectAllCollection()">All</button>
              <button class="btn btn-sell-all" id="multiSellBtn" style="font-size:0.72rem;padding:0.3rem 0.6rem" onclick="sellMultiSelected()" disabled>💰 Sell Selected</button>
            </div>
          </div>
          <div class="right-panel-scroll">
            <div class="collection-grid" id="collectionGrid">
              <div class="collection-empty">🥚 No Pokémon yet.<br>Keep clicking!</div>
            </div>
          </div>
        </div>

        <!-- POKÉDEX PANEL -->
        <div id="rightPanel-pokedex" class="right-panel" style="display:none">
          <div class="right-panel-scroll" id="pokedexWidget">
            <div style="color:var(--muted);text-align:center;font-size:0.8rem;padding:1rem">Loading…</div>
          </div>
        </div>

      </div>
    </div>

  </div>

    <!-- ══ CHAT COLUMN ══ -->
    <div class="col-chat">
      <div class="card chat-card">
        <div class="card-header" style="justify-content:space-between;flex-shrink:0">
          <span>💬 Chat</span>
          <span class="chat-online-count" id="chatOnlineCount"></span>
        </div>
        <div class="chat-messages" id="chatMessages"></div>
        <div class="chat-input-row">
          <input class="chat-input" id="chatInput" type="text" maxlength="200" placeholder="Message…" autocomplete="off">
          <button class="chat-send-btn" id="chatSendBtn" onclick="chatSend()">➤</button>
        </div>
      </div>
    </div>

  </div>
</div><!-- /appScreen -->

<!-- ══ HATCH MODAL ══ -->
<div class="modal-overlay" id="hatchModalOverlay">
  <div class="modal-box">
    <div class="modal-tag">✨ A wild Pokémon hatched!</div>
    <h2 id="hatchName" class="modal-title">???</h2>
    <img class="modal-sprite" id="hatchSprite" src="" alt="">
    <div id="hatchTypes" class="modal-types"></div>
    <div class="modal-meta" id="hatchMeta"></div>
    <div class="modal-stat-pill">⚡ Passive income: <strong id="hatchXp"></strong></div>
    <button class="btn btn-yellow btn-full" style="margin-top:1.5rem" onclick="closeHatchModal()">🎉 Awesome!</button>
  </div>
</div>

<!-- ══ POKÉMON INSPECT + SELL MODAL ══ -->
<div class="modal-overlay" id="pokeModal">
  <div class="modal-box" style="max-width:420px">
    <div class="pm-header">
      <div>
        <div class="modal-tag" id="pmId">#001</div>
        <h2 class="modal-title" id="pmName">???</h2>
      </div>
      <div class="pm-count-wrap">
        <div class="pm-count" id="pmCount">×1</div>
        <div class="pm-count-label">owned</div>
      </div>
    </div>
    <img class="modal-sprite" id="pmSprite" src="" alt="" style="width:140px;height:140px">
    <div id="pmTypes" class="modal-types"></div>
    <div class="modal-meta" id="pmMeta"></div>
    <div class="pm-income-row">
      <div class="modal-stat-pill">🏅 Base XP: <strong id="pmXp"></strong></div>
      <div class="modal-stat-pill">⚡ <strong id="pmCPS"></strong></div>
    </div>
    <div id="pmStats" style="width:100%;text-align:left;margin-bottom:0.75rem"></div>
    <div class="sell-section">
      <div class="sell-title">💰 Sell</div>
      <div class="sell-row">
        <div class="sell-info">
          <div class="sell-price" id="pmSellPrice">🪙 — each</div>
          <div class="sell-price-all" id="pmSellAllPrice"></div>
        </div>
        <div class="sell-btns">
          <button class="btn btn-sell-one" onclick="sellPokemon(false)">Sell 1</button>
          <button class="btn btn-sell-all" id="pmSellAllBtn" onclick="sellPokemon(true)">Sell All</button>
        </div>
      </div>
    </div>
    <div id="pmTradeContainer" style="margin-top:0.5rem"></div>
    <button class="btn btn-ghost btn-full" style="margin-top:0.5rem" onclick="closePokeModal()">Close</button>
  </div>
</div>

<!-- ══ USER COLLECTION VIEWER ══ -->
<div class="modal-overlay" id="userCollModal">
  <div class="modal-box" style="max-width:500px;max-height:85vh;overflow-y:auto">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:0.25rem">
      <h2 id="ucModalTitle" style="font-size:1.4rem;font-family:'Fredoka One',cursive">Collection</h2>
      <button class="btn btn-ghost" style="padding:0.3rem 0.75rem;font-size:0.75rem" onclick="closeUserCollModal()">✕</button>
    </div>
    <div style="font-size:0.75rem;color:var(--muted);margin-bottom:1rem" id="ucMeta"></div>
    <div class="collection-grid" id="ucGrid"></div>
  </div>
</div>

<!-- ══ ACCEPT TRADE MODAL ══ -->
<div class="modal-overlay" id="acceptTradeModal">
  <div class="modal-box" style="max-width:380px">
    <h2 id="atmTitle" class="modal-title" style="font-size:1.3rem;margin-bottom:0.75rem">Accept Trade</h2>
    <div id="atmOffer" style="font-weight:800;color:var(--green);margin-bottom:0.4rem;font-size:0.9rem"></div>
    <div id="atmWant"  style="font-size:0.8rem;color:var(--muted);margin-bottom:1rem"></div>
    <div style="margin-bottom:0.75rem">
      <label style="font-size:0.75rem;color:var(--muted);display:block;margin-bottom:0.35rem">Give one of your Pokémon:</label>
      <select class="input" id="atmGivePoke" style="font-size:0.8rem;padding:0.45rem 0.6rem"></select>
    </div>
    <div style="display:flex;gap:0.5rem">
      <button class="btn btn-yellow" style="flex:1" onclick="confirmAcceptTrade()">✅ Confirm Trade</button>
      <button class="btn btn-ghost"  style="flex:1" onclick="closeAcceptTradeModal()">Cancel</button>
    </div>
  </div>
</div>

<!-- ══ OPTIONS MENU (bottom-right) ══ -->
<div class="reset-wrap">
  <button class="reset-btn" id="resetBtn" onclick="openResetMenu()" title="Options">⚙</button>
  <div class="reset-menu" id="resetMenu">
    <div class="reset-menu-title">⚙️ Options</div>
    <button class="btn btn-ghost btn-full" onclick="switchUser()" style="font-size:0.78rem;margin-bottom:0.75rem">🚪 Log Out</button>

    <!-- Set / Change Password -->
    <div style="border-top:1px solid rgba(255,255,255,0.08);padding-top:0.75rem;margin-bottom:0.75rem">
      <div style="font-size:0.7rem;color:var(--muted);font-weight:700;text-transform:uppercase;margin-bottom:0.4rem">🔒 Account Password</div>
      <div id="passwordHint" style="font-size:0.7rem;color:var(--muted);margin-bottom:0.5rem">Set a password to protect your account</div>
      <input class="input" id="setPasswordInput"  type="password" placeholder="New password (min 4 chars)" style="font-size:0.78rem;margin-bottom:0.4rem;padding:0.4rem 0.6rem" autocomplete="new-password">
      <input class="input" id="setPasswordInput2" type="password" placeholder="Confirm password" style="font-size:0.78rem;margin-bottom:0.4rem;padding:0.4rem 0.6rem" autocomplete="new-password">
      <button class="btn btn-yellow btn-full" style="font-size:0.78rem" onclick="savePassword()">💾 Save Password</button>
    </div>

    <!-- Preferences -->
    <div style="border-top:1px solid rgba(255,255,255,0.08);padding-top:0.75rem;margin-bottom:0.75rem">
      <div style="font-size:0.7rem;color:var(--muted);font-weight:700;text-transform:uppercase;margin-bottom:0.5rem">⚙️ Preferences</div>
      <label style="display:flex;align-items:center;gap:0.5rem;cursor:pointer;font-size:0.78rem;color:var(--text)">
        <input type="checkbox" id="hideHatchCb" onchange="toggleHideHatch(this)" style="width:15px;height:15px;accent-color:var(--yellow)">
        Skip hatch popup
      </label>
      <div style="font-size:0.65rem;color:var(--muted);margin-top:0.25rem;margin-left:23px">Modal still blocked during hatching — no auto-hatch exploit</div>
    </div>

    <!-- Danger Zone -->
    <div class="reset-danger-zone">
      <div style="font-size:0.68rem;color:var(--red);font-weight:900;text-transform:uppercase;margin-bottom:0.4rem">⚠️ Danger Zone</div>
      <input class="input" id="resetConfirmInput" type="text" placeholder='Type "RESET" to confirm' style="font-size:0.78rem;margin-bottom:0.4rem;padding:0.4rem 0.6rem">
      <button class="btn btn-full" style="background:var(--red);color:#fff;font-size:0.78rem" onclick="confirmReset()">💀 Reset Everything</button>
    </div>
  </div>
</div>

<!-- ══ USE ITEM MODAL ══ -->
<div class="modal-overlay" id="useItemModal">
  <div class="modal-box" style="max-width:380px">
    <h2 id="useItemTitle" class="modal-title" style="font-size:1.2rem;margin-bottom:0.4rem">Use Item</h2>
    <div id="useItemDesc" style="font-size:0.78rem;color:var(--muted);margin-bottom:1rem"></div>
    <div style="margin-bottom:0.75rem">
      <label style="font-size:0.75rem;color:var(--muted);display:block;margin-bottom:0.35rem">Choose a Pokémon:</label>
      <select class="input" id="useItemPokePicker" style="font-size:0.8rem;padding:0.45rem 0.6rem" onchange="updateUseItemPreview()"></select>
    </div>
    <div style="margin-bottom:0.75rem">
      <label style="font-size:0.75rem;color:var(--muted);display:block;margin-bottom:0.35rem">Quantity:</label>
      <div style="display:flex;align-items:center;gap:0.5rem">
        <button class="btn btn-ghost" style="padding:0.3rem 0.65rem;font-size:1rem;line-height:1" onclick="adjustCandyQty(-1)">−</button>
        <input class="input" id="useItemQty" type="number" min="1" value="1" style="width:64px;text-align:center;font-size:0.9rem;padding:0.35rem 0.5rem" oninput="updateUseItemPreview()">
        <button class="btn btn-ghost" style="padding:0.3rem 0.65rem;font-size:1rem;line-height:1" onclick="adjustCandyQty(1)">+</button>
        <button class="btn btn-ghost" style="padding:0.3rem 0.6rem;font-size:0.7rem" onclick="setMaxCandyQty()">Max</button>
      </div>
    </div>
    <div id="useItemPreview" style="font-size:0.78rem;color:var(--muted);background:rgba(255,255,255,0.04);border-radius:8px;padding:0.5rem 0.7rem;margin-bottom:0.75rem;display:none"></div>
    <div style="display:flex;gap:0.5rem">
      <button class="btn btn-yellow" id="useItemConfirmBtn" style="flex:1" onclick="confirmUseItem()">✅ Use Candy</button>
      <button class="btn btn-ghost"  style="flex:1" onclick="closeUseItemModal()">Cancel</button>
    </div>
  </div>
</div>

<!-- ══ ARENA JOIN MODAL ══ -->
<div class="modal-overlay" id="arenaJoinModal">
  <div class="modal-box" style="max-width:380px">
    <h2 class="modal-title" style="font-size:1.2rem;margin-bottom:.4rem">⚔️ Join Battle</h2>
    <div id="arenaJoinWagerInfo" style="font-size:.78rem;color:var(--yellow);margin-bottom:.85rem;padding:.4rem .6rem;background:rgba(251,191,36,.08);border-radius:7px"></div>
    <div style="margin-bottom:.75rem">
      <label style="font-size:.75rem;color:var(--muted);display:block;margin-bottom:.35rem">Your Fighter:</label>
      <select class="input" id="arenaJoinPicker" style="font-size:.8rem;padding:.45rem .6rem"></select>
    </div>
    <div style="display:flex;gap:.5rem">
      <button class="btn btn-yellow" id="arenaJoinConfirmBtn" style="flex:1" onclick="confirmArenaJoin()">⚔️ Fight!</button>
      <button class="btn btn-ghost" style="flex:1" onclick="closeArenaJoinModal()">Cancel</button>
    </div>
  </div>
</div>

<!-- ══ BATTLE RESULT MODAL ══ -->
<div class="modal-overlay" id="battleResultModal">
  <div class="modal-box" style="max-width:420px">
    <h2 id="brTitle" class="modal-title" style="font-size:1.4rem;margin-bottom:.75rem">⚔️ Battle</h2>
    <div style="display:flex;align-items:center;justify-content:space-around;margin-bottom:.75rem;gap:.5rem">
      <div style="text-align:center">
        <img id="brCreatorSprite" src="" style="width:72px;height:72px;object-fit:contain" onerror="this.style.display='none'">
        <div id="brCreatorName" style="font-size:.72rem;font-weight:700;margin-top:.25rem"></div>
        <div id="brCreatorHp" style="font-size:.65rem;color:var(--muted)"></div>
      </div>
      <div style="font-family:'Fredoka One',cursive;font-size:1.2rem;color:var(--muted)">VS</div>
      <div style="text-align:center">
        <img id="brChallengerSprite" src="" style="width:72px;height:72px;object-fit:contain" onerror="this.style.display='none'">
        <div id="brChallengerName" style="font-size:.72rem;font-weight:700;margin-top:.25rem"></div>
        <div id="brChallengerHp" style="font-size:.65rem;color:var(--muted)"></div>
      </div>
    </div>
    <div id="brWinner" style="text-align:center;font-family:'Fredoka One',cursive;font-size:1.1rem;color:var(--yellow);margin-bottom:.25rem"></div>
    <div id="brReward" style="text-align:center;font-size:.85rem;color:var(--green);font-weight:700;margin-bottom:.75rem"></div>
    <details style="margin-bottom:.75rem">
      <summary style="font-size:.75rem;color:var(--muted);cursor:pointer;margin-bottom:.4rem">📜 Battle Log</summary>
      <div id="brLog" style="font-size:.68rem;color:var(--muted);max-height:160px;overflow-y:auto;background:rgba(255,255,255,.03);border-radius:7px;padding:.5rem;line-height:1.7"></div>
    </details>
    <button class="btn btn-yellow btn-full" onclick="closeBattleResultModal()">Close</button>
  </div>
</div>

<!-- ══ FUSE MODAL ══ -->
<div class="modal-overlay" id="fuseModal">
  <div class="modal-box" style="max-width:360px">
    <h2 id="fuseModalTitle" class="modal-title" style="font-size:1.1rem;margin-bottom:.6rem">✨ Fuse Pokémon</h2>
    <img id="fuseModalSprite" src="" style="width:90px;height:90px;object-fit:contain;display:block;margin:0 auto .6rem" onerror="this.style.display='none'">
    <div id="fuseModalInfo" style="margin-bottom:.85rem"></div>
    <div style="display:flex;gap:.5rem">
      <button class="btn btn-yellow" id="fuseConfirmBtn" style="flex:1">✨ Fuse</button>
      <button class="btn btn-ghost" style="flex:1" onclick="closeFuseModal()">Cancel</button>
    </div>
  </div>
</div>

<!-- ══ REROLL MODAL ══ -->
<div class="modal-overlay" id="rerollModal">
  <div class="modal-box" style="max-width:420px">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.6rem">
      <h2 class="modal-title" style="font-size:1.1rem;margin:0">🎲 Pokémon Reroll</h2>
      <button class="btn btn-ghost" style="padding:.25rem .6rem;font-size:.78rem" onclick="closeRerollModal()">✕</button>
    </div>
    <div style="font-size:.75rem;color:var(--muted);margin-bottom:.75rem">Select exactly <strong style="color:var(--text)">10 copies</strong> to sacrifice. You'll receive 1 random Pokémon you don't own yet — <strong style="color:var(--yellow)">free</strong>.</div>
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.5rem">
      <span id="rerollCount" style="font-size:.82rem;font-weight:800">0/10 selected</span>
      <button class="btn" style="background:none;border:none;color:var(--muted);font-size:.72rem;padding:0;cursor:pointer" onclick="G_reroll.selected={};renderRerollModal()">Clear</button>
    </div>
    <div id="rerollGrid" style="max-height:280px;overflow-y:auto;display:flex;flex-direction:column;gap:.3rem;margin-bottom:.75rem"></div>
    <div style="display:flex;gap:.5rem">
      <button class="btn btn-yellow" id="rerollConfirmBtn" onclick="confirmReroll('manual')" disabled style="flex:1">🎲 Reroll!</button>
      <button class="btn" id="rerollAllBtn" onclick="confirmReroll('all')" style="flex:1;background:rgba(248,113,113,.15);border:1px solid rgba(248,113,113,.3);color:var(--red)" title="Sacrifice ALL duplicate copies (keeps 1 of each), get 1 new Pokémon per 10 sacrificed">⚡ Use All Copies</button>
    </div>
    <div style="font-size:.65rem;color:var(--muted);margin-top:.4rem;text-align:center">⚡ Use All Copies keeps 1 of each Pokémon and gives 1 new per 10 sacrificed</div>
  </div>
</div>

<!-- Toast -->
<div class="toast-wrap" id="toastWrap"></div>

<script src="script.js"></script>
<script>
setInterval(()=>{
  if(!G||!G.username) return;
  const el=document.getElementById('statMult');
  if(el) el.textContent=formatNum(totalCPS())+'/s';
},1000);
</script>
</body>
</html>
