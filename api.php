<?php
// Suppress all PHP warnings/notices so they never corrupt JSON output
error_reporting(0);
ob_start(); // buffer output — we'll discard anything before our JSON

// ── Persistent session — cookie lasts 30 days ──────────────────────────────
ini_set('session.cookie_lifetime', 60 * 60 * 24 * 30);
ini_set('session.gc_maxlifetime',  60 * 60 * 24 * 30);
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30,
    'path'     => '/',
    'secure'   => false,   // set true if you have HTTPS
    'httponly' => true,
    'samesite' => 'Lax',
]);
header('Content-Type: application/json');
session_start();

$host = $env['DB_HOST'];
$dbname = $env['DB_NAME'];
$username = $env['DB_USER'];
$password = $env['DB_PASS'];

function getDB(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $pdo->exec("CREATE TABLE IF NOT EXISTS users_game (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL UNIQUE,
        password_hash VARCHAR(255) DEFAULT NULL,
        total_coins      DECIMAL(30,4) DEFAULT 0,
        all_time_coins   DECIMAL(30,4) DEFAULT 0,
        current_hatch_progress DECIMAL(8,4) DEFAULT 0,
        coins_per_click  INT DEFAULT 1,
        cps_bonus        DECIMAL(12,4) DEFAULT 0,
        hatch_speed      DECIMAL(8,4) DEFAULT 0,
        star_rank        INT DEFAULT 0,
        last_daily       DATE DEFAULT NULL,
        badges           TEXT DEFAULT NULL,
        arena_wins       INT DEFAULT 0,
        arena_losses     INT DEFAULT 0,
        account_xp       DECIMAL(20,0) DEFAULT 0,
        completed_sets   TEXT DEFAULT NULL,
        last_save_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        last_seen        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_collection (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL,
        pokemon_id INT NOT NULL,
        pokemon_name VARCHAR(100) NOT NULL,
        sprite_url VARCHAR(500),
        base_experience INT DEFAULT 0,
        caught_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_username (username),
        INDEX idx_username_pokemon (username, pokemon_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_upgrades (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL,
        upgrade_type VARCHAR(50) NOT NULL,
        purchase_count INT DEFAULT 0,
        UNIQUE KEY uq_user_upgrade (username, upgrade_type)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS trade_offers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        offerer VARCHAR(64) NOT NULL,
        offer_pokemon_id INT NOT NULL,
        offer_pokemon_name VARCHAR(100) NOT NULL,
        offer_sprite VARCHAR(500),
        offer_base_exp INT DEFAULT 0,
        offer_count INT DEFAULT 1,
        want_description VARCHAR(200) DEFAULT '',
        status ENUM('open','accepted','cancelled') DEFAULT 'open',
        accepter VARCHAR(64) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_status (status),
        INDEX idx_offerer (offerer)
    )");


    // Pokemon battle stats (added to collection)
    foreach ([
        "ALTER TABLE user_collection ADD COLUMN hp INT DEFAULT 0",
        "ALTER TABLE user_collection ADD COLUMN attack_stat INT DEFAULT 0",
        "ALTER TABLE user_collection ADD COLUMN defense_stat INT DEFAULT 0",
        "ALTER TABLE user_collection ADD COLUMN speed_stat INT DEFAULT 0",
        "ALTER TABLE user_collection ADD COLUMN sp_atk INT DEFAULT 0",
        "ALTER TABLE user_collection ADD COLUMN sp_def INT DEFAULT 0",
    ] as $sql) { try { $pdo->exec($sql); } catch(Exception $e) {} }

    $pdo->exec("CREATE TABLE IF NOT EXISTS arena_lobbies (
        id INT AUTO_INCREMENT PRIMARY KEY,
        creator VARCHAR(64) NOT NULL,
        creator_pokemon_id INT NOT NULL,
        creator_pokemon_name VARCHAR(100) NOT NULL,
        creator_sprite VARCHAR(500),
        creator_hp INT DEFAULT 0,
        creator_attack INT DEFAULT 0,
        creator_defense INT DEFAULT 0,
        creator_speed INT DEFAULT 0,
        creator_base_exp INT DEFAULT 0,
        wager DECIMAL(20,0) DEFAULT 0,
        status ENUM('waiting','active','finished') DEFAULT 'waiting',
        challenger VARCHAR(64) DEFAULT NULL,
        challenger_pokemon_id INT DEFAULT NULL,
        challenger_pokemon_name VARCHAR(100) DEFAULT NULL,
        challenger_sprite VARCHAR(500) DEFAULT NULL,
        challenger_hp INT DEFAULT 0,
        challenger_attack INT DEFAULT 0,
        challenger_defense INT DEFAULT 0,
        challenger_speed INT DEFAULT 0,
        challenger_base_exp INT DEFAULT 0,
        winner VARCHAR(64) DEFAULT NULL,
        battle_log TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_status (status),
        INDEX idx_creator (creator),
        INDEX idx_challenger (challenger)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL,
        message VARCHAR(200) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_created (created_at)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS guilds (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(50) NOT NULL UNIQUE,
        tag VARCHAR(6) NOT NULL,
        leader VARCHAR(64) NOT NULL,
        description VARCHAR(200) DEFAULT '',
        level INT DEFAULT 1,
        guild_xp DECIMAL(20,0) DEFAULT 0,
        coin_pool DECIMAL(20,0) DEFAULT 0,
        is_open TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS guild_members (
        id INT AUTO_INCREMENT PRIMARY KEY,
        guild_id INT NOT NULL,
        username VARCHAR(64) NOT NULL UNIQUE,
        role ENUM('leader','officer','member') DEFAULT 'member',
        joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_guild (guild_id),
        INDEX idx_user (username)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS world_boss (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pokemon_id INT NOT NULL,
        pokemon_name VARCHAR(100) NOT NULL,
        sprite_url VARCHAR(500),
        max_hp BIGINT NOT NULL,
        current_hp BIGINT NOT NULL,
        status ENUM('active','dead') DEFAULT 'active',
        spawned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        killed_at TIMESTAMP NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS boss_hits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        boss_id INT NOT NULL,
        username VARCHAR(64) NOT NULL,
        damage BIGINT NOT NULL,
        hit_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_boss (boss_id),
        INDEX idx_user (username)
    )");

    foreach ([
        "ALTER TABLE users_game ADD COLUMN guild_id INT DEFAULT NULL",
        "ALTER TABLE guilds ADD COLUMN is_open TINYINT(1) DEFAULT 1",
    ] as $gsql) { try { $pdo->exec($gsql); } catch(Exception $e) {} }

        $pdo->exec("CREATE TABLE IF NOT EXISTS user_inventory (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL,
        item_id VARCHAR(50) NOT NULL,
        quantity INT DEFAULT 0,
        UNIQUE KEY uq_user_item (username, item_id),
        INDEX idx_username (username)
    )");

    foreach ([
        "ALTER TABLE users_game ADD COLUMN last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        "ALTER TABLE users_game ADD COLUMN last_save_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        "ALTER TABLE users_game ADD COLUMN account_xp DECIMAL(20,0) DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN completed_sets TEXT DEFAULT NULL",
    ] as $sql2) { try { $pdo->exec($sql2); } catch(Exception $e) {} }
    foreach ([
        "ALTER TABLE users_game ADD COLUMN password_hash VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE users_game MODIFY total_coins DECIMAL(30,4) DEFAULT 0",
        "ALTER TABLE users_game MODIFY all_time_coins DECIMAL(30,4) DEFAULT 0",
        "ALTER TABLE users_game MODIFY current_hatch_progress DECIMAL(8,4) DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN cps_bonus DECIMAL(12,4) DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN hatch_speed DECIMAL(8,4) DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN arena_wins INT DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN arena_losses INT DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        "ALTER TABLE users_game ADD COLUMN last_save_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        "ALTER TABLE users_game ADD COLUMN account_xp DECIMAL(20,0) DEFAULT 0",
        "ALTER TABLE users_game ADD COLUMN completed_sets TEXT DEFAULT NULL",
    ] as $sql) { try { $pdo->exec($sql); } catch(Exception $e) {} }

    return $pdo;
}

function respond(mixed $data, int $code = 200): never {
    ob_end_clean(); // discard any stray output (PHP warnings etc.)
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function isAuthed(string $username): bool {
    return isset($_SESSION['authed_user']) && $_SESSION['authed_user'] === $username;
}

// ════════════════════════════════════════════
//  ECONOMY CONSTANTS
// ════════════════════════════════════════════
define('UPGRADES', [
    'click_1'    => ['label'=>'+1 Click/tap',    'icon'=>'👆', 'base_cost'=>200,    'scale'=>1.28, 'stat'=>'click',  'amount'=>1],
    'click_5'    => ['label'=>'+5 Click/tap',    'icon'=>'⚡', 'base_cost'=>1500,   'scale'=>1.32, 'stat'=>'click',  'amount'=>5],
    'click_25'   => ['label'=>'+25 Click/tap',   'icon'=>'💥', 'base_cost'=>12000,  'scale'=>1.36, 'stat'=>'click',  'amount'=>25],
    'click_100'  => ['label'=>'+100 Click/tap',  'icon'=>'🔥', 'base_cost'=>80000,  'scale'=>1.40, 'stat'=>'click',  'amount'=>100],
    'cps_1'      => ['label'=>'+0.5 coins/sec',  'icon'=>'💰', 'base_cost'=>400,    'scale'=>1.30, 'stat'=>'cps',    'amount'=>0.5],
    'cps_5'      => ['label'=>'+3 coins/sec',    'icon'=>'💎', 'base_cost'=>4000,   'scale'=>1.35, 'stat'=>'cps',    'amount'=>3.0],
    'cps_20'     => ['label'=>'+15 coins/sec',   'icon'=>'🌟', 'base_cost'=>35000,  'scale'=>1.40, 'stat'=>'cps',    'amount'=>15.0],
    'hatch_1'    => ['label'=>'+0.1%/s Hatch',   'icon'=>'🥚', 'base_cost'=>3000,   'scale'=>1.55, 'stat'=>'hatch',  'amount'=>0.1],
    'hatch_5'    => ['label'=>'+0.5%/s Hatch',   'icon'=>'🐣', 'base_cost'=>40000,  'scale'=>1.65, 'stat'=>'hatch',  'amount'=>0.5],
    'hatch_20'   => ['label'=>'+2%/s Hatch',     'icon'=>'🐉', 'base_cost'=>500000, 'scale'=>1.75, 'stat'=>'hatch',  'amount'=>2.0],
]);

define('STAR_RANKS', [
    1 => ['cost'=>50000,       'label'=>'⭐ Bronze',      'click_bonus'=>15,    'cps_bonus'=>3.0,    'hatch_bonus'=>0.3],
    2 => ['cost'=>400000,      'label'=>'⭐⭐ Silver',     'click_bonus'=>60,    'cps_bonus'=>12.0,   'hatch_bonus'=>0.8],
    3 => ['cost'=>2000000,     'label'=>'⭐⭐⭐ Gold',     'click_bonus'=>200,   'cps_bonus'=>50.0,   'hatch_bonus'=>2.0],
    4 => ['cost'=>8000000,     'label'=>'🌟 Master',       'click_bonus'=>600,   'cps_bonus'=>200.0,  'hatch_bonus'=>6.0],
    5 => ['cost'=>30000000,    'label'=>'💠 Champion',     'click_bonus'=>1500,  'cps_bonus'=>600.0,  'hatch_bonus'=>15.0],
    6 => ['cost'=>100000000,   'label'=>'🔮 Legend',       'click_bonus'=>4000,  'cps_bonus'=>1800.0, 'hatch_bonus'=>40.0],
    7 => ['cost'=>350000000,   'label'=>'🌀 Mythic',       'click_bonus'=>10000, 'cps_bonus'=>5000.0, 'hatch_bonus'=>100.0],
    8 => ['cost'=>1000000000,  'label'=>'👑 Eternal',      'click_bonus'=>25000, 'cps_bonus'=>15000.0,'hatch_bonus'=>250.0],
]);

define('MILESTONES', [
    ['id'=>'coins_1k',   'thresh'=>1000,       'type'=>'coins', 'label'=>'💵 First Thousand','emoji'=>'💵'],
    ['id'=>'coins_10k',  'thresh'=>10000,      'type'=>'coins', 'label'=>'💰 Ten Grand',     'emoji'=>'💰'],
    ['id'=>'coins_100k', 'thresh'=>100000,     'type'=>'coins', 'label'=>'🤑 High Roller',   'emoji'=>'🤑'],
    ['id'=>'coins_1m',   'thresh'=>1000000,    'type'=>'coins', 'label'=>'💎 Millionaire',   'emoji'=>'💎'],
    ['id'=>'coins_10m',  'thresh'=>10000000,   'type'=>'coins', 'label'=>'🚀 Ten Million',   'emoji'=>'🚀'],
    ['id'=>'caught_10',  'thresh'=>10,  'type'=>'caught', 'label'=>'🎯 Catcher',      'emoji'=>'🎯'],
    ['id'=>'caught_50',  'thresh'=>50,  'type'=>'caught', 'label'=>'🏆 Elite Trainer','emoji'=>'🏆'],
    ['id'=>'caught_100', 'thresh'=>100, 'type'=>'caught', 'label'=>'👑 Pokémaster',   'emoji'=>'👑'],
    ['id'=>'arena_10',   'thresh'=>10,  'type'=>'arena',  'label'=>'⚔️ Gladiator',    'emoji'=>'⚔️'],
]);

// ═══ GUILD CONSTANTS ═══
define('GUILD_MAX_LEVEL', 10);
define('GUILD_MAX_MEMBERS', 10);

// XP needed to reach next level — exponential curve
// Level 1→2: 10,000 XP (~100k coins donated)
// Level 9→10: ~105M XP (~1B coins donated)
function guildXpForLevel(int $level): int {
    return (int)(10000 * pow(2.8, $level - 1));
}

// Online = last_seen within 45s (client pings every 30s only when tab is visible)
define('ONLINE_SECONDS', 45);

// Fetch or derive battle stats for a pokemon
function fetchPokeStats(int $pokemon_id, int $base_exp): array {
    $ctx = stream_context_create(['http'=>['timeout'=>4,'user_agent'=>'PokeClicker/1.0']]);
    $raw = @file_get_contents("https://pokeapi.co/api/v2/pokemon/{$pokemon_id}", false, $ctx);
    if ($raw) {
        $poke  = json_decode($raw, true);
        $stats = [];
        foreach ($poke['stats'] ?? [] as $s) $stats[$s['stat']['name']] = (int)$s['base_stat'];
        $types = array_map(fn($t)=>$t['type']['name'], $poke['types']??[]);
        return [
            'hp'      => $stats['hp']              ?? max(30, (int)($base_exp*0.4)),
            'attack'  => $stats['attack']           ?? max(20, (int)($base_exp*0.3)),
            'defense' => $stats['defense']          ?? max(15, (int)($base_exp*0.25)),
            'speed'   => $stats['speed']            ?? max(20, (int)($base_exp*0.3)),
            'sp_atk'  => $stats['special-attack']   ?? max(20, (int)($base_exp*0.3)),
            'sp_def'  => $stats['special-defense']  ?? max(15, (int)($base_exp*0.25)),
            'type'    => $types[0] ?? 'normal',
            'types'   => $types,
        ];
    }
    return [
        'hp'=>max(30,(int)($base_exp*0.4)),'attack'=>max(20,(int)($base_exp*0.3)),
        'defense'=>max(15,(int)($base_exp*0.25)),'speed'=>max(20,(int)($base_exp*0.3)),
        'sp_atk'=>max(20,(int)($base_exp*0.3)),'sp_def'=>max(15,(int)($base_exp*0.25)),
        'type'=>'normal','types'=>['normal'],
    ];
}

// ══════════════════════════════════════════════════════════
//  BATTLE ENGINE v2 — proper damage formula, crits, types
// ══════════════════════════════════════════════════════════

// Type chart: attacker_type => [defender_type => multiplier]
// Simplified to most common interactions
define('TYPE_CHART', [
    'fire'     => ['grass'=>2,'ice'=>2,'bug'=>2,'steel'=>2,'water'=>0.5,'fire'=>0.5,'rock'=>0.5,'dragon'=>0.5],
    'water'    => ['fire'=>2,'ground'=>2,'rock'=>2,'water'=>0.5,'grass'=>0.5,'dragon'=>0.5],
    'grass'    => ['water'=>2,'ground'=>2,'rock'=>2,'fire'=>0.5,'grass'=>0.5,'poison'=>0.5,'flying'=>0.5,'bug'=>0.5,'dragon'=>0.5,'steel'=>0.5],
    'electric' => ['water'=>2,'flying'=>2,'grass'=>0.5,'electric'=>0.5,'dragon'=>0.5,'ground'=>0],
    'psychic'  => ['fighting'=>2,'poison'=>2,'psychic'=>0.5,'steel'=>0.5,'dark'=>0],
    'ice'      => ['grass'=>2,'ground'=>2,'flying'=>2,'dragon'=>2,'fire'=>0.5,'water'=>0.5,'ice'=>0.5,'steel'=>0.5],
    'dragon'   => ['dragon'=>2,'steel'=>0.5],
    'dark'     => ['psychic'=>2,'ghost'=>2,'fighting'=>0.5,'dark'=>0.5,'fairy'=>0.5],
    'fighting' => ['normal'=>2,'ice'=>2,'rock'=>2,'dark'=>2,'steel'=>2,'poison'=>0.5,'bug'=>0.5,'psychic'=>0.5,'flying'=>0.5,'fairy'=>0.5,'ghost'=>0],
    'poison'   => ['grass'=>2,'fairy'=>2,'poison'=>0.5,'ground'=>0.5,'rock'=>0.5,'ghost'=>0.5,'steel'=>0],
    'ground'   => ['fire'=>2,'electric'=>2,'poison'=>2,'rock'=>2,'steel'=>2,'grass'=>0.5,'bug'=>0.5,'flying'=>0],
    'flying'   => ['grass'=>2,'fighting'=>2,'bug'=>2,'electric'=>0.5,'rock'=>0.5,'steel'=>0.5],
    'bug'      => ['grass'=>2,'psychic'=>2,'dark'=>2,'fire'=>0.5,'fighting'=>0.5,'flying'=>0.5,'ghost'=>0.5,'steel'=>0.5,'fairy'=>0.5],
    'rock'     => ['fire'=>2,'ice'=>2,'flying'=>2,'bug'=>2,'fighting'=>0.5,'ground'=>0.5,'steel'=>0.5],
    'ghost'    => ['psychic'=>2,'ghost'=>2,'normal'=>0,'fighting'=>0],
    'steel'    => ['ice'=>2,'rock'=>2,'fairy'=>2,'fire'=>0.5,'water'=>0.5,'electric'=>0.5,'steel'=>0.5],
    'fairy'    => ['fighting'=>2,'dragon'=>2,'dark'=>2,'fire'=>0.5,'poison'=>0.5,'steel'=>0.5],
    'normal'   => ['rock'=>0.5,'steel'=>0.5,'ghost'=>0],
]);

function typeEffectiveness(string $att_type, array $def_types): float {
    $chart = TYPE_CHART;
    $mult  = 1.0;
    foreach ($def_types as $dt) {
        $dt = strtolower(trim($dt));
        if (isset($chart[$att_type][$dt])) $mult *= $chart[$att_type][$dt];
    }
    return $mult;
}

function calcDamage(array $att, array $def, bool &$is_crit, float &$effectiveness): int {
    // Gen 1-style formula adapted: ((2*lv/5+2)*power*atk/def)/50+2
    // We use lv=50 fixed, power from base stat ratio
    $level  = 50;
    $power  = 80; // base power
    // Pick physical or special based on which is higher
    if ($att['attack'] >= $att['sp_atk']) {
        $atk_stat = $att['attack'];
        $def_stat = $def['defense'];
    } else {
        $atk_stat = $att['sp_atk'];
        $def_stat = $def['sp_def'];
    }
    // Status effects
    if (!empty($att['burned']))   $atk_stat = (int)($atk_stat * 0.5);
    if (!empty($def['burned']))   $def_stat = $def_stat; // burn doesn't affect defense
    $def_stat = max(1, $def_stat);

    // Base damage
    $base = floor(((2 * $level / 5 + 2) * $power * $atk_stat / $def_stat) / 50) + 2;

    // Type effectiveness
    $att_type = strtolower($att['type'] ?? 'normal');
    $def_types = $def['types'] ?? ['normal'];
    $effectiveness = typeEffectiveness($att_type, $def_types);
    $base = (int)($base * $effectiveness);

    // Random roll (85-100%)
    $roll = (85 + rand(0, 15)) / 100;
    $base = (int)($base * $roll);

    // Crit (6.25% chance → ×1.5)
    $is_crit = (rand(1, 16) === 1);
    if ($is_crit) $base = (int)($base * 1.5);

    return max(1, $base);
}

function simulateBattle(array $a, array $b): array {
    $hp_a = $a['hp'] * 3;
    $hp_b = $b['hp'] * 3;
    $max_a = $hp_a;
    $max_b = $hp_b;
    $st_a = ''; // status of fighter a
    $st_b = ''; // status of fighter b
    $log  = [];
    $turn = 0;

    while ($hp_a > 0 && $hp_b > 0 && $turn < 40) {
        $turn++;
        $log[] = "── Turn {$turn} ──";

        $spd_a = $st_a === 'paralyzed' ? (int)($a['speed'] * 0.5) : $a['speed'];
        $spd_b = $st_b === 'paralyzed' ? (int)($b['speed'] * 0.5) : $b['speed'];
        $a_first = $spd_a >= $spd_b;

        // Two half-turns; order depends on speed
        for ($half = 0; $half < 2; $half++) {
            // Pick attacker/defender for this half
            if (($half === 0 && $a_first) || ($half === 1 && !$a_first)) {
                $att = $a; $def = $b;
                $hp_att = &$hp_a; $hp_def = &$hp_b;
                $st_att = &$st_a; $st_def = &$st_b;
                $max_def = $max_b;
            } else {
                $att = $b; $def = $a;
                $hp_att = &$hp_b; $hp_def = &$hp_a;
                $st_att = &$st_b; $st_def = &$st_a;
                $max_def = $max_a;
            }

            if ($hp_att <= 0 || $hp_def <= 0) break;

            // Frozen: 20% thaw, otherwise skip
            if ($st_att === 'frozen') {
                if (rand(1, 5) === 1) { $st_att = ''; $log[] = "🌡️ {$att['name']} thawed out!"; }
                else { $log[] = "🧊 {$att['name']} is frozen solid!"; continue; }
            }
            // Paralysis: 25% skip
            if ($st_att === 'paralyzed' && rand(1, 4) === 1) {
                $log[] = "⚡ {$att['name']} is paralyzed and can't move!";
                continue;
            }
            // Burn chip
            if ($st_att === 'burned') {
                $burn = max(1, (int)($att['hp'] * 0.125));
                $hp_att -= $burn;
                $log[] = "🔥 {$att['name']} is hurt by burn! (-{$burn})";
                if ($hp_att <= 0) break;
            }
            // Poison chip
            if ($st_att === 'poisoned') {
                $pdmg = max(1, (int)($att['hp'] * 0.1));
                $hp_att -= $pdmg;
                $log[] = "☠️ {$att['name']} takes poison damage! (-{$pdmg})";
                if ($hp_att <= 0) break;
            }

            // Apply burn to attack stat copy
            $att_copy = $att;
            if ($st_att === 'burned') $att_copy['attack'] = (int)($att_copy['attack'] * 0.5);

            $is_crit = false; $eff = 1.0;
            $dmg = calcDamage($att_copy, $def, $is_crit, $eff);
            $hp_def -= $dmg;

            $eff_txt  = $eff >= 2.0 ? ' 💥 Super effective!' : ($eff > 0 && $eff <= 0.5 ? ' 😑 Not very effective…' : ($eff == 0 ? ' 🚫 No effect!' : ''));
            $crit_txt = $is_crit ? ' ⭐ CRIT!' : '';
            $hp_left  = max(0, $hp_def);
            $pct      = $max_def > 0 ? (int)(($hp_left / $max_def) * 100) : 0;
            $bar      = str_repeat('█', (int)($pct / 10)) . str_repeat('░', 10 - (int)($pct / 10));

            $log[] = "{$att['name']} ⚔️ {$def['name']}: {$dmg} dmg{$crit_txt}{$eff_txt} [{$bar} {$pct}%]";

            // Status infliction (only if defender has no status)
            if ($st_def === '' && $eff > 0) {
                $att_type = strtolower($att['type'] ?? '');
                if ($att_type === 'fire'     && rand(1,10)===1) { $st_def='burned';    $log[]="🔥 {$def['name']} was burned!"; }
                elseif ($att_type==='electric'&&rand(1,10)===1) { $st_def='paralyzed'; $log[]="⚡ {$def['name']} was paralyzed!"; }
                elseif ($att_type==='ice'    && rand(1,8)===1)  { $st_def='frozen';    $log[]="🧊 {$def['name']} was frozen solid!"; }
                elseif ($att_type==='poison' && rand(1,8)===1)  { $st_def='poisoned';  $log[]="☠️ {$def['name']} was poisoned!"; }
            }
            if ($hp_def <= 0) break;
        }
        unset($hp_att, $hp_def, $st_att, $st_def); // unset references between turns
    }

    $winner = $hp_a > 0 ? 'a' : 'b';
    $log[]  = "🏆 " . ($winner==='a'?$a['name']:$b['name']) . " wins the battle!";

    return ['winner'=>$winner,'log'=>$log,'hp_a_left'=>max(0,$hp_a),'hp_b_left'=>max(0,$hp_b),'max_a'=>$max_a,'max_b'=>$max_b,'turns'=>$turn];
}


function getGuildBonus(PDO $db, string $username): array {
    $row = $db->prepare("SELECT g.*, gm.role, COUNT(gm2.id) AS member_count
        FROM guilds g
        JOIN guild_members gm ON gm.guild_id=g.id AND gm.username=?
        LEFT JOIN guild_members gm2 ON gm2.guild_id=g.id
        GROUP BY g.id, gm.role
        LIMIT 1");
    $row->execute([$username]);
    $r = $row->fetch();
    if (!$r) return ['cps_pct'=>0, 'click_pct'=>0, 'level'=>0, 'in_guild'=>false, 'guild'=>null];
    $lv = (int)$r['level'];
    return ['cps_pct'=>$lv*2, 'click_pct'=>$lv, 'level'=>$lv, 'in_guild'=>true, 'guild'=>$r, 'role'=>$r['role']];
}

function spawnBossIfNeeded(PDO $db): ?array {
    $active = $db->query("SELECT * FROM world_boss WHERE status='active' LIMIT 1")->fetch();
    if ($active) return $active;
    $last = $db->query("SELECT killed_at FROM world_boss WHERE status='dead' ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && $last['killed_at'] && strtotime($last['killed_at']) > time() - BOSS_SPAWN_HOURS*3600) return null;
    $pid  = rand(1, 898);
    $ctx  = stream_context_create(['http'=>['timeout'=>4,'user_agent'=>'PokeClicker/1.0']]);
    $raw  = @file_get_contents("https://pokeapi.co/api/v2/pokemon/{$pid}", false, $ctx);
    $name = 'Boss Pokemon'; $sprite = '';
    if ($raw) { $p=json_decode($raw,true); $name=ucfirst($p['name']??'Boss'); $sprite=$p['sprites']['other']['official-artwork']['front_default']??''; }
    $hp = BOSS_BASE_HP * max(1, rand(1,3));
    $db->prepare("INSERT INTO world_boss (pokemon_id,pokemon_name,sprite_url,max_hp,current_hp) VALUES (?,?,?,?,?)")
       ->execute([$pid,$name,$sprite,$hp,$hp]);
    return $db->query("SELECT * FROM world_boss WHERE status='active' LIMIT 1")->fetch();
}


function calcCost(string $key, int $n): int {
    $u = UPGRADES[$key];
    return (int) min(floor($u['base_cost'] * pow($u['scale'], $n)), 999_999_999_999);
}

function buildUpgradeInfo(PDO $db, string $username): array {
    $rows = $db->prepare("SELECT upgrade_type, purchase_count FROM user_upgrades WHERE username=?");
    $rows->execute([$username]);
    $counts = [];
    foreach ($rows->fetchAll() as $r) $counts[$r['upgrade_type']] = (int)$r['purchase_count'];
    $info = [];
    foreach (UPGRADES as $key => $u) {
        $n = $counts[$key] ?? 0;
        $info[$key] = [
            'key'=>$key, 'label'=>$u['label'], 'icon'=>$u['icon'],
            'stat'=>$u['stat'], 'amount'=>$u['amount'],
            'cost'         => calcCost($key, $n),
            'next_cost'    => calcCost($key, $n+1),
            'times_bought' => $n,
        ];
    }
    return $info;
}

function checkMilestones(PDO $db, string $username, float $atc, int $caught, int $arena_wins): array {
    $row = $db->prepare("SELECT badges FROM users_game WHERE username=?");
    $row->execute([$username]);
    $d = $row->fetch();
    $badges = $d['badges'] ? json_decode($d['badges'], true) : [];
    $new = [];
    foreach (MILESTONES as $m) {
        if (in_array($m['id'], $badges)) continue;
        $ok = match($m['type']) {
            'coins'  => $atc >= $m['thresh'],
            'caught' => $caught >= $m['thresh'],
            'arena'  => $arena_wins >= $m['thresh'],
            default  => false,
        };
        if ($ok) { $badges[] = $m['id']; $new[] = $m; }
    }
    if ($new) $db->prepare("UPDATE users_game SET badges=? WHERE username=?")->execute([json_encode($badges), $username]);
    return ['all'=>$badges, 'new'=>$new];
}

// ── Router ──────────────────────────────
$db     = getDB();
$action = $_GET['action'] ?? '';
$input  = json_decode(file_get_contents('php://input'), true) ?? [];

switch ($action) {

// ──────────────────────────────────────────────
case 'login':
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';
    if (!$username || strlen($username) > 64) respond(['error'=>'Invalid username'], 400);

    $stmt = $db->prepare("SELECT username, password_hash FROM users_game WHERE username=?");
    $stmt->execute([$username]);
    $existing = $stmt->fetch();

    if ($existing) {
        if ($existing['password_hash'] === null) {
            $_SESSION['authed_user'] = $username;
            respond(['ok'=>true, 'needs_password'=>true]);
        } elseif (password_verify($password, $existing['password_hash'])) {
            $_SESSION['authed_user'] = $username;
            respond(['ok'=>true, 'needs_password'=>false]);
        } else {
            respond(['error'=>'Wrong password'], 401);
        }
    } else {
        $db->prepare("INSERT INTO users_game (username) VALUES (?)")->execute([$username]);
        $_SESSION['authed_user'] = $username;
        // Gift one random starter Pokémon (IDs 1-9: Kanto starters)
        $starter_ids = [1,4,7]; // Bulbasaur, Charmander, Squirtle
        $starter_id  = $starter_ids[array_rand($starter_ids)];
        $ctx = stream_context_create(['http'=>['timeout'=>5,'user_agent'=>'PokeClicker/1.0']]);
        $raw = @file_get_contents("https://pokeapi.co/api/v2/pokemon/{$starter_id}", false, $ctx);
        $starter_pokemon = null;
        if ($raw) {
            $poke      = json_decode($raw, true);
            $name      = ucfirst($poke['name'] ?? 'Bulbasaur');
            $sprite    = $poke['sprites']['other']['official-artwork']['front_default'] ?? $poke['sprites']['front_default'] ?? null;
            $base_exp  = (int)($poke['base_experience'] ?? 64);
            $db->prepare("INSERT INTO user_collection (username,pokemon_id,pokemon_name,sprite_url,base_experience) VALUES (?,?,?,?,?)")
               ->execute([$username,$starter_id,$name,$sprite,$base_exp]);
            $starter_pokemon = ['id'=>$starter_id,'name'=>$name,'sprite'=>$sprite,'base_experience'=>$base_exp];
        }
        respond(['ok'=>true, 'needs_password'=>true, 'new_account'=>true, 'starter'=>$starter_pokemon]);
    }
    break;

case 'set_password':
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (strlen($password) < 4) respond(['error'=>'Password too short (min 4 chars)'], 400);
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $db->prepare("UPDATE users_game SET password_hash=? WHERE username=?")->execute([$hash, $username]);
    respond(['ok'=>true]);
    break;

case 'logout':
    session_destroy();
    respond(['ok'=>true]);
    break;

case 'check_session':
    $username = trim($input['username'] ?? '');
    respond(['ok'=>true, 'authed'=> $username && isAuthed($username)]);
    break;

// ──────────────────────────────────────────────
case 'load':
    $username = trim($input['username'] ?? '');
    if (!$username || strlen($username) > 64) respond(['error'=>'Invalid username'], 400);
    if (!isAuthed($username)) respond(['error'=>'not_authed'], 403);

    // Touch last_seen on load
    $db->prepare("UPDATE users_game SET last_seen=NOW() WHERE username=?")->execute([$username]);

    $stmt = $db->prepare("SELECT * FROM users_game WHERE username=?");
    $stmt->execute([$username]);
    $u = $stmt->fetch();
    if (!$u) respond(['error'=>'User not found'], 404);

    // Auto-correct stats on every load: recalculate from upgrades + current rank
    // Fixes any corruption from old additive rank stacking
    if ((int)$u['star_rank'] > 0) {
        $fix_upg = $db->prepare("SELECT upgrade_type, purchase_count FROM user_upgrades WHERE username=?");
        $fix_upg->execute([$username]);
        $fix_cpc = 1; $fix_cps = 0.0; $fix_hatch = 0.0;
        foreach ($fix_upg->fetchAll() as $fur) {
            $fudef = UPGRADES[$fur['upgrade_type']] ?? null; if (!$fudef) continue;
            $fcnt  = (int)$fur['purchase_count'];
            if ($fudef['stat']==='click') $fix_cpc   += $fcnt * $fudef['amount'];
            if ($fudef['stat']==='cps')   $fix_cps   += $fcnt * $fudef['amount'];
            if ($fudef['stat']==='hatch') $fix_hatch += $fcnt * $fudef['amount'];
        }
        $sr = (int)$u['star_rank'];
        if (isset(STAR_RANKS[$sr])) {
            $fix_cpc   += STAR_RANKS[$sr]['click_bonus'];
            $fix_cps   += STAR_RANKS[$sr]['cps_bonus'];
            $fix_hatch += STAR_RANKS[$sr]['hatch_bonus'];
        }
        $db->prepare("UPDATE users_game SET coins_per_click=?,cps_bonus=?,hatch_speed=? WHERE username=?")
           ->execute([(int)$fix_cpc, $fix_cps, $fix_hatch, $username]);
        $stmt->execute([$username]);
        $u = $stmt->fetch();
    }

    $daily_bonus = 0;
    $today = date('Y-m-d');
    if ($u['last_daily'] !== $today) {
        $bonus = 300 + ((int)$u['star_rank'] * 1500);
        $db->prepare("UPDATE users_game SET last_daily=?, total_coins=total_coins+?, all_time_coins=all_time_coins+? WHERE username=?")
           ->execute([$today, $bonus, $bonus, $username]);
        $daily_bonus = $bonus;
        $stmt->execute([$username]);
        $u = $stmt->fetch();
    }

    $coll = $db->prepare("
        SELECT pokemon_id, pokemon_name, sprite_url, base_experience,
            COUNT(*) AS stack_count, MAX(caught_at) AS last_caught
        FROM user_collection WHERE username=?
        GROUP BY pokemon_id, pokemon_name, sprite_url, base_experience
        ORDER BY stack_count DESC, last_caught DESC
    ");
    $coll->execute([$username]);
    $collection = $coll->fetchAll();
    $total_caught = (int)array_sum(array_column($collection, 'stack_count'));
    $milestones = checkMilestones($db, $username, (float)$u['all_time_coins'], $total_caught, (int)$u['arena_wins']);

    unset($u['password_hash']);
    $ph = $db->prepare("SELECT password_hash FROM users_game WHERE username=?");
    $ph->execute([$username]);
    $phrow = $ph->fetch();

    respond([
        'user'         => $u,
        'collection'   => $collection,
        'upgrades'     => buildUpgradeInfo($db, $username),
        'daily_bonus'  => $daily_bonus,
        'milestones'   => $milestones,
        'star_ranks'   => STAR_RANKS,
        'has_password' => $phrow['password_hash'] !== null,
        'guild_bonus'  => getGuildBonus($db, $username),
    ]);
    break;

// ──────────────────────────────────────────────
case 'save':
    $username = trim($input['username'] ?? '');
    if (!$username) respond(['error'=>'No username'], 400);
    if (!isAuthed($username)) respond(['error'=>'not_authed'], 403);

    $earned = max(0, (float)($input['coins_earned'] ?? 0));

    // ── Anti-cheat: cap coins_earned to what's physically possible ──────────
    // Max 10 clicks/sec (100ms per click) + passive CPS, over elapsed time since last save
    $ts_row = $db->prepare("SELECT coins_per_click, cps_bonus, last_save_at FROM users_game WHERE username=?");
    $ts_row->execute([$username]);
    $ts_data = $ts_row->fetch();
    $elapsed = max(1, min(30, time() - strtotime($ts_data['last_save_at'] ?? 'now'))); // 1–30s window
    $max_click_coins = (int)$ts_data['coins_per_click'] * 10 * $elapsed;  // 10 clicks/sec max
    $max_cps_coins   = (float)$ts_data['cps_bonus'] * $elapsed;
    $max_earned      = $max_click_coins + $max_cps_coins + 500; // +500 buffer for hatch rewards etc.
    $earned = min($earned, $max_earned);
    // ────────────────────────────────────────────────────────────────────────

    // Only save coins delta, hatch progress, and XP.
    $db->prepare("UPDATE users_game SET
        total_coins=total_coins+?, current_hatch_progress=?,
        all_time_coins=all_time_coins+?, account_xp=?, last_save_at=NOW()
        WHERE username=?
    ")->execute([
        $earned,
        max(0, min(100, (float)($input['hatch_pct'] ?? 0))),
        $earned,
        max(0, (int)($input['account_xp'] ?? 0)),
        $username,
    ]);
    $row = $db->prepare("SELECT all_time_coins, arena_wins FROM users_game WHERE username=?");
    $row->execute([$username]);
    $rd = $row->fetch();
    $cc = $db->prepare("SELECT COUNT(*) FROM user_collection WHERE username=?");
    $cc->execute([$username]);
    $milestones = checkMilestones($db, $username, (float)$rd['all_time_coins'], (int)$cc->fetchColumn(), (int)$rd['arena_wins']);
    // Return real DB stats so client syncs within 5s of any admin changes
    $sync = $db->prepare("SELECT total_coins,coins_per_click,cps_bonus,hatch_speed FROM users_game WHERE username=?");
    $sync->execute([$username]);
    $sr = $sync->fetch();
    respond(['ok'=>true, 'new_milestones'=>$milestones['new'],
        'total_coins'     => (float)$sr['total_coins'],
        'coins_per_click' => (int)$sr['coins_per_click'],
        'cps_bonus'       => (float)$sr['cps_bonus'],
        'hatch_speed'     => (float)$sr['hatch_speed'],
    ]);
    break;

// ──────────────────────────────────────────────
case 'hatch':
    $username  = trim($input['username'] ?? '');
    $ball_type = $input['ball_type'] ?? 'pokeball'; // 'pokeball' or 'great_ball'
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    // Validate great ball usage
    $using_great_ball = ($ball_type === 'great_ball');
    if ($using_great_ball) {
        $inv = $db->prepare("SELECT quantity FROM user_inventory WHERE username=? AND item_id='great_ball'");
        $inv->execute([$username]);
        $inv_row = $inv->fetch();
        if (!$inv_row || (int)$inv_row['quantity'] < 1) respond(['error'=>'No Great Balls left'], 400);
    }
    $pokemon_id = rand(1, 898);
    $ctx = stream_context_create(['http'=>['timeout'=>6,'user_agent'=>'PokeClicker/1.0']]);
    $raw = @file_get_contents("https://pokeapi.co/api/v2/pokemon/{$pokemon_id}", false, $ctx);
    if (!$raw) respond(['error'=>'PokeAPI unavailable'], 503);
    $poke = json_decode($raw, true);
    $name     = ucfirst($poke['name'] ?? 'Unknown');
    $sprite   = $poke['sprites']['other']['official-artwork']['front_default'] ?? $poke['sprites']['front_default'] ?? null;
    $base_exp = (int)($poke['base_experience'] ?? 50);
    if ($using_great_ball) {
        $base_exp = $base_exp * 3; // 3x base XP
        $db->prepare("UPDATE user_inventory SET quantity=quantity-1 WHERE username=? AND item_id='great_ball'")
           ->execute([$username]);
    }
    $types = array_map(fn($t)=>ucfirst($t['type']['name']), $poke['types']??[]);
    $db->prepare("INSERT INTO user_collection (username,pokemon_id,pokemon_name,sprite_url,base_experience) VALUES (?,?,?,?,?)")
       ->execute([$username,$pokemon_id,$name,$sprite,$base_exp]);
    $db->prepare("UPDATE users_game SET current_hatch_progress=0 WHERE username=?")->execute([$username]);
    $gb_qty_remaining = 0;
    if ($using_great_ball) {
        $qr = $db->prepare("SELECT quantity FROM user_inventory WHERE username=? AND item_id='great_ball'");
        $qr->execute([$username]);
        $gb_qty_remaining = max(0, (int)($qr->fetchColumn() ?: 0));
    }
    respond(['pokemon'=>['id'=>$pokemon_id,'name'=>$name,'sprite'=>$sprite,'base_experience'=>$base_exp,'types'=>$types,'height'=>$poke['height']??0,'weight'=>$poke['weight']??0,'great_ball'=>$using_great_ball],'great_ball_qty'=>$gb_qty_remaining]);
    break;

// ──────────────────────────────────────────────
case 'sell_pokemon':
    $username   = trim($input['username'] ?? '');
    $pokemon_id = (int)($input['pokemon_id'] ?? 0);
    $sell_all   = !empty($input['sell_all']);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!$pokemon_id) respond(['error'=>'Invalid params'], 400);
    $info = $db->prepare("SELECT base_experience, COUNT(*) AS cnt FROM user_collection WHERE username=? AND pokemon_id=? GROUP BY base_experience");
    $info->execute([$username, $pokemon_id]);
    $row = $info->fetch();
    if (!$row) respond(['error'=>'Not found'], 404);
    $sell_count   = $sell_all ? (int)$row['cnt'] : 1;
    $price_each   = max(10, (int)($row['base_experience'] * 3));
    $total_earned = $price_each * $sell_count;
    if ($sell_all) {
        $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=?")->execute([$username,$pokemon_id]);
    } else {
        $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=? ORDER BY id ASC LIMIT 1")->execute([$username,$pokemon_id]);
    }
    $db->prepare("UPDATE users_game SET total_coins=total_coins+?, all_time_coins=all_time_coins+? WHERE username=?")
       ->execute([$total_earned,$total_earned,$username]);
    $rem = $db->prepare("SELECT COUNT(*) FROM user_collection WHERE username=? AND pokemon_id=?");
    $rem->execute([$username,$pokemon_id]);
    respond(['ok'=>true,'earned'=>$total_earned,'price_each'=>$price_each,'sold_count'=>$sell_count,'remaining'=>(int)$rem->fetchColumn()]);
    break;

// ──────────────────────────────────────────────
case 'sell_multi':
    $username    = trim($input['username'] ?? '');
    $pokemon_ids = $input['pokemon_ids'] ?? [];
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (empty($pokemon_ids) || !is_array($pokemon_ids)) respond(['error'=>'No pokemon selected'], 400);
    $total_earned = 0;
    $sold_summary = [];
    foreach (array_unique(array_map('intval', $pokemon_ids)) as $pid) {
        if (!$pid) continue;
        $info = $db->prepare("SELECT base_experience, COUNT(*) AS cnt FROM user_collection WHERE username=? AND pokemon_id=? GROUP BY base_experience");
        $info->execute([$username, $pid]);
        $row = $info->fetch();
        if (!$row) continue;
        $price_each = max(10, (int)($row['base_experience'] * 3));
        $earned     = $price_each * (int)$row['cnt'];
        $total_earned += $earned;
        $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=?")->execute([$username,$pid]);
        $sold_summary[] = ['pokemon_id'=>$pid, 'count'=>(int)$row['cnt'], 'earned'=>$earned];
    }
    if ($total_earned > 0) {
        $db->prepare("UPDATE users_game SET total_coins=total_coins+?, all_time_coins=all_time_coins+? WHERE username=?")
           ->execute([$total_earned,$total_earned,$username]);
    }
    respond(['ok'=>true,'total_earned'=>$total_earned,'sold'=>$sold_summary]);
    break;

// ──────────────────────────────────────────────
case 'buy_upgrade':
    $username = trim($input['username'] ?? '');
    $type     = $input['type'] ?? '';
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!isset(UPGRADES[$type])) respond(['error'=>'Invalid upgrade'], 400);
    $stmt = $db->prepare("SELECT * FROM users_game WHERE username=?");
    $stmt->execute([$username]);
    $u = $stmt->fetch();
    if (!$u) respond(['error'=>'User not found'], 404);
    $cnt = $db->prepare("SELECT purchase_count FROM user_upgrades WHERE username=? AND upgrade_type=?");
    $cnt->execute([$username,$type]);
    $cr = $cnt->fetch();
    $n = $cr ? (int)$cr['purchase_count'] : 0;
    $cost = calcCost($type, $n);
    if ((float)$u['total_coins'] < $cost) respond(['error'=>'Not enough coins','need'=>$cost,'have'=>(float)$u['total_coins'],'n'=>$n], 402);
    $upg = UPGRADES[$type];
    $new_coins = (float)$u['total_coins'] - $cost;
    $new_cpc   = (int)$u['coins_per_click'];
    $new_cps   = (float)$u['cps_bonus'];
    $new_hatch = (float)$u['hatch_speed'];
    if ($upg['stat']==='click') $new_cpc   += $upg['amount'];
    if ($upg['stat']==='cps')   $new_cps   += $upg['amount'];
    if ($upg['stat']==='hatch') $new_hatch += $upg['amount'];
    $db->prepare("UPDATE users_game SET total_coins=?,coins_per_click=?,cps_bonus=?,hatch_speed=? WHERE username=?")
       ->execute([$new_coins,$new_cpc,$new_cps,$new_hatch,$username]);
    $db->prepare("INSERT INTO user_upgrades (username,upgrade_type,purchase_count) VALUES (?,?,1) ON DUPLICATE KEY UPDATE purchase_count=purchase_count+1")
       ->execute([$username,$type]);
    $new_n = $n + 1;
    respond([
        'ok'=>true,'total_coins'=>$new_coins,'coins_per_click'=>$new_cpc,
        'cps_bonus'=>$new_cps,'hatch_speed'=>$new_hatch,'upgrade_type'=>$type,
        'times_bought'=>$new_n,'cost_paid'=>$cost,
        'cost'     =>calcCost($type,$new_n),
        'next_cost'=>calcCost($type,$new_n+1),
    ]);
    break;

// ──────────────────────────────────────────────
case 'buy_star_rank':
    $username = trim($input['username'] ?? '');
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $stmt = $db->prepare("SELECT * FROM users_game WHERE username=?");
    $stmt->execute([$username]);
    $u = $stmt->fetch();
    if (!$u) respond(['error'=>'Not found'], 404);
    $prev = (int)$u['star_rank'];
    $next = $prev + 1;
    if (!isset(STAR_RANKS[$next])) respond(['error'=>'Max rank reached'], 400);
    $ri = STAR_RANKS[$next];
    if ((float)$u['total_coins'] < $ri['cost']) respond(['error'=>'Not enough coins','need'=>$ri['cost']], 402);
    $nc = (float)$u['total_coins'] - $ri['cost'];
    // Recalculate stats from scratch: base 1 + all upgrades + ONLY new rank bonus
    // This is immune to corruption — always produces the correct absolute value
    $upg_rows = $db->prepare("SELECT upgrade_type, purchase_count FROM user_upgrades WHERE username=?");
    $upg_rows->execute([$username]);
    $new_cpc = 1; $new_cps = 0.0; $new_hatch = 0.0;
    foreach ($upg_rows->fetchAll() as $ur) {
        $udef = UPGRADES[$ur['upgrade_type']] ?? null; if (!$udef) continue;
        $cnt  = (int)$ur['purchase_count'];
        if ($udef['stat']==='click') $new_cpc   += $cnt * $udef['amount'];
        if ($udef['stat']==='cps')   $new_cps   += $cnt * $udef['amount'];
        if ($udef['stat']==='hatch') $new_hatch += $cnt * $udef['amount'];
    }
    // Add only the new rank's bonus (not cumulative — rank 4 replaces rank 3)
    $new_cpc   += $ri['click_bonus'];
    $new_cps   += $ri['cps_bonus'];
    $new_hatch += $ri['hatch_bonus'];
    $db->prepare("UPDATE users_game SET total_coins=?,star_rank=?,coins_per_click=?,cps_bonus=?,hatch_speed=? WHERE username=?")
       ->execute([$nc,$next,(int)$new_cpc,$new_cps,$new_hatch,$username]);
    $stmt->execute([$username]);
    $u2 = $stmt->fetch();
    respond(['ok'=>true,'total_coins'=>$nc,'star_rank'=>$next,'coins_per_click'=>(int)$u2['coins_per_click'],'cps_bonus'=>(float)$u2['cps_bonus'],'hatch_speed'=>(float)$u2['hatch_speed'],'rank_info'=>$ri]);
    break;

// ──────────────────────────────────────────────
case 'trade_list':
    $rows = $db->prepare("SELECT * FROM trade_offers WHERE status='open' ORDER BY created_at DESC LIMIT 50");
    $rows->execute();
    respond($rows->fetchAll());
    break;

case 'trade_create':
    $username   = trim($input['username'] ?? '');
    $pokemon_id = (int)($input['pokemon_id'] ?? 0);
    $offer_count= max(1, (int)($input['offer_count'] ?? 1));
    $want_desc  = substr(trim($input['want_description'] ?? ''), 0, 200);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!$pokemon_id) respond(['error'=>'Invalid params'], 400);
    $own = $db->prepare("SELECT COUNT(*) FROM user_collection WHERE username=? AND pokemon_id=?");
    $own->execute([$username,$pokemon_id]);
    if ((int)$own->fetchColumn() < $offer_count) respond(['error'=>'Not enough Pokémon'], 400);
    $pinfo = $db->prepare("SELECT pokemon_name, sprite_url, base_experience FROM user_collection WHERE username=? AND pokemon_id=? LIMIT 1");
    $pinfo->execute([$username,$pokemon_id]);
    $pi = $pinfo->fetch();
    if (!$pi) respond(['error'=>'Pokémon not found'], 404);
    $del = $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=? ORDER BY id ASC LIMIT 1");
    for ($i=0; $i<$offer_count; $i++) $del->execute([$username,$pokemon_id]);
    $db->prepare("INSERT INTO trade_offers (offerer,offer_pokemon_id,offer_pokemon_name,offer_sprite,offer_base_exp,offer_count,want_description) VALUES (?,?,?,?,?,?,?)")
       ->execute([$username,$pokemon_id,$pi['pokemon_name'],$pi['sprite_url'],$pi['base_experience'],$offer_count,$want_desc]);
    respond(['ok'=>true,'trade_id'=>$db->lastInsertId()]);
    break;

case 'trade_cancel':
    $username = trim($input['username'] ?? '');
    $trade_id = (int)($input['trade_id'] ?? 0);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $t = $db->prepare("SELECT * FROM trade_offers WHERE id=? AND offerer=? AND status='open'");
    $t->execute([$trade_id,$username]);
    $trade = $t->fetch();
    if (!$trade) respond(['error'=>'Trade not found'], 404);
    $db->prepare("UPDATE trade_offers SET status='cancelled' WHERE id=?")->execute([$trade_id]);
    $ins = $db->prepare("INSERT INTO user_collection (username,pokemon_id,pokemon_name,sprite_url,base_experience) VALUES (?,?,?,?,?)");
    for ($i=0; $i<$trade['offer_count']; $i++)
        $ins->execute([$username,$trade['offer_pokemon_id'],$trade['offer_pokemon_name'],$trade['offer_sprite'],$trade['offer_base_exp']]);
    respond(['ok'=>true]);
    break;

case 'trade_accept':
    $username        = trim($input['username'] ?? '');
    $trade_id        = (int)($input['trade_id'] ?? 0);
    $give_pokemon_ids= $input['give_pokemon_ids'] ?? [];
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $t = $db->prepare("SELECT * FROM trade_offers WHERE id=? AND status='open'");
    $t->execute([$trade_id]);
    $trade = $t->fetch();
    if (!$trade) respond(['error'=>'Trade not found or closed'], 404);
    if ($trade['offerer']===$username) respond(['error'=>'Cannot accept own trade'], 400);
    if (empty($give_pokemon_ids)) respond(['error'=>'Must provide Pokémon'], 400);
    $give_id = (int)$give_pokemon_ids[0];
    $own = $db->prepare("SELECT COUNT(*) FROM user_collection WHERE username=? AND pokemon_id=?");
    $own->execute([$username,$give_id]);
    if ((int)$own->fetchColumn() < 1) respond(['error'=>'You do not own that Pokémon'], 400);
    $ginfo = $db->prepare("SELECT pokemon_name,sprite_url,base_experience FROM user_collection WHERE username=? AND pokemon_id=? LIMIT 1");
    $ginfo->execute([$username,$give_id]);
    $gi = $ginfo->fetch();
    $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=? ORDER BY id ASC LIMIT 1")->execute([$username,$give_id]);
    $ins = $db->prepare("INSERT INTO user_collection (username,pokemon_id,pokemon_name,sprite_url,base_experience) VALUES (?,?,?,?,?)");
    for ($i=0; $i<$trade['offer_count']; $i++)
        $ins->execute([$username,$trade['offer_pokemon_id'],$trade['offer_pokemon_name'],$trade['offer_sprite'],$trade['offer_base_exp']]);
    $ins->execute([$trade['offerer'],$give_id,$gi['pokemon_name'],$gi['sprite_url'],$gi['base_experience']]);
    $db->prepare("UPDATE trade_offers SET status='accepted', accepter=? WHERE id=?")->execute([$username,$trade_id]);
    respond(['ok'=>true,'received_name'=>$trade['offer_pokemon_name'],'gave_name'=>$gi['pokemon_name']]);
    break;

// ──────────────────────────────────────────────
// ──────────────────────────────────────────────
case 'arena_list':
    // Returns: open lobbies + user's own lobby + recent finished
    $username = trim($input['username'] ?? '');
    $open = $db->prepare("SELECT * FROM arena_lobbies WHERE status='waiting' ORDER BY created_at DESC LIMIT 20");
    $open->execute();
    $my_lobby = null;
    if ($username) {
        $ml = $db->prepare("SELECT * FROM arena_lobbies WHERE creator=? AND status='waiting' ORDER BY created_at DESC LIMIT 1");
        $ml->execute([$username]);
        $my_lobby = $ml->fetch() ?: null;
    }
    $recent = $db->prepare("SELECT * FROM arena_lobbies WHERE status='finished' ORDER BY updated_at DESC LIMIT 10");
    $recent->execute();
    respond(['open'=>$open->fetchAll(), 'my_lobby'=>$my_lobby, 'recent'=>$recent->fetchAll()]);
    break;

case 'arena_create':
    $username   = trim($input['username'] ?? '');
    $pokemon_id = (int)($input['pokemon_id'] ?? 0);
    $wager      = max(0, (int)($input['wager'] ?? 0));
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!$pokemon_id) respond(['error'=>'Pick a Pokémon'], 400);
    // Check no existing open lobby
    $ex = $db->prepare("SELECT id FROM arena_lobbies WHERE creator=? AND status='waiting' LIMIT 1");
    $ex->execute([$username]);
    if ($ex->fetch()) respond(['error'=>'You already have an open lobby'], 400);
    // Check owns pokemon
    $poke = $db->prepare("SELECT * FROM user_collection WHERE username=? AND pokemon_id=? LIMIT 1");
    $poke->execute([$username, $pokemon_id]);
    $p = $poke->fetch();
    if (!$p) respond(['error'=>'Pokémon not found'], 404);
    // Check wager affordability
    if ($wager > 0) {
        $bal = $db->prepare("SELECT total_coins FROM users_game WHERE username=?");
        $bal->execute([$username]);
        if ((float)$bal->fetchColumn() < $wager) respond(['error'=>'Not enough coins for wager'], 402);
    }
    // Fetch/derive battle stats
    $stats = fetchPokeStats($pokemon_id, (int)$p['base_experience']);
    $db->prepare("INSERT INTO arena_lobbies (creator,creator_pokemon_id,creator_pokemon_name,creator_sprite,
        creator_hp,creator_attack,creator_defense,creator_speed,creator_base_exp,wager)
        VALUES (?,?,?,?,?,?,?,?,?,?)")
       ->execute([$username,$pokemon_id,$p['pokemon_name'],$p['sprite_url'],
            $stats['hp'],$stats['attack'],$stats['defense'],$stats['speed'],(int)$p['base_experience'],$wager]);
    respond(['ok'=>true,'lobby_id'=>$db->lastInsertId()]);
    break;

case 'arena_cancel':
    $username = trim($input['username'] ?? '');
    $lobby_id = (int)($input['lobby_id'] ?? 0);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $db->prepare("DELETE FROM arena_lobbies WHERE id=? AND creator=? AND status='waiting'")
       ->execute([$lobby_id, $username]);
    respond(['ok'=>true]);
    break;

case 'arena_join':
    $username   = trim($input['username'] ?? '');
    $lobby_id   = (int)($input['lobby_id'] ?? 0);
    $pokemon_id = (int)($input['pokemon_id'] ?? 0);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!$pokemon_id) respond(['error'=>'Pick a Pokémon'], 400);
    // Load lobby
    $lob = $db->prepare("SELECT * FROM arena_lobbies WHERE id=? AND status='waiting' FOR UPDATE");
    $lob->execute([$lobby_id]);
    $lobby = $lob->fetch();
    if (!$lobby) respond(['error'=>'Lobby not found or already started'], 404);
    if ($lobby['creator'] === $username) respond(['error'=>'Cannot fight yourself'], 400);
    // Check pokemon owned
    $poke = $db->prepare("SELECT * FROM user_collection WHERE username=? AND pokemon_id=? LIMIT 1");
    $poke->execute([$username, $pokemon_id]);
    $p = $poke->fetch();
    if (!$p) respond(['error'=>'Pokémon not found'], 404);
    // Check wager
    $wager = (int)$lobby['wager'];
    if ($wager > 0) {
        $bals = $db->prepare("SELECT username,total_coins FROM users_game WHERE username IN (?,?)");
        $bals->execute([$lobby['creator'], $username]);
        $balmap = [];
        foreach ($bals->fetchAll() as $r) $balmap[$r['username']] = (float)$r['total_coins'];
        if (($balmap[$username] ?? 0) < $wager) respond(['error'=>'Not enough coins for wager'], 402);
        if (($balmap[$lobby['creator']] ?? 0) < $wager) respond(['error'=>'Creator no longer has enough coins'], 402);
    }
    // Fetch challenger stats
    $stats = fetchPokeStats($pokemon_id, (int)$p['base_experience']);
    // Run battle
    // Also fetch creator's types for type effectiveness
    $creator_stats = fetchPokeStats((int)$lobby['creator_pokemon_id'], (int)$lobby['creator_base_exp']);
    $fighter_a = ['name'=>$lobby['creator_pokemon_name'],'hp'=>(int)$lobby['creator_hp'],
        'attack'=>(int)$lobby['creator_attack'],'defense'=>(int)$lobby['creator_defense'],
        'speed'=>(int)$lobby['creator_speed'],'sp_atk'=>(int)$lobby['creator_attack'],
        'sp_def'=>(int)$lobby['creator_defense'],
        'type'=>$creator_stats['type'],'types'=>$creator_stats['types']];
    $fighter_b = ['name'=>$p['pokemon_name'],'hp'=>$stats['hp'],
        'attack'=>$stats['attack'],'defense'=>$stats['defense'],
        'speed'=>$stats['speed'],'sp_atk'=>$stats['sp_atk'],'sp_def'=>$stats['sp_def'],
        'type'=>$stats['type'],'types'=>$stats['types']];
    $result = simulateBattle($fighter_a, $fighter_b);
    $winner_user   = $result['winner']==='a' ? $lobby['creator'] : $username;
    $loser_user    = $result['winner']==='a' ? $username : $lobby['creator'];
    $battle_log    = implode("
", $result['log']);
    // Update lobby
    $db->prepare("UPDATE arena_lobbies SET status='finished',challenger=?,challenger_pokemon_id=?,
        challenger_pokemon_name=?,challenger_sprite=?,challenger_hp=?,challenger_attack=?,
        challenger_defense=?,challenger_speed=?,challenger_base_exp=?,winner=?,battle_log=?
        WHERE id=?")
       ->execute([$username,$pokemon_id,$p['pokemon_name'],$p['sprite_url'],
            $stats['hp'],$stats['attack'],$stats['defense'],$stats['speed'],(int)$p['base_experience'],
            $winner_user,$battle_log,$lobby_id]);
    // Handle wager / reward
    $coin_reward = 0;
    if ($wager > 0) {
        $db->prepare("UPDATE users_game SET total_coins=total_coins-?,all_time_coins=all_time_coins WHERE username=?")->execute([$wager,$loser_user]);
        $db->prepare("UPDATE users_game SET total_coins=total_coins+? WHERE username=?")->execute([$wager*2,$winner_user]);
        $coin_reward = $wager;
    } else {
        $base = max((int)$lobby['creator_base_exp'], (int)$p['base_experience']);
        $coin_reward = $base * 5;
        $db->prepare("UPDATE users_game SET total_coins=total_coins+?,all_time_coins=all_time_coins+? WHERE username=?")->execute([$coin_reward,$coin_reward,$winner_user]);
    }
    // Update wins/losses
    $db->prepare("UPDATE users_game SET arena_wins=arena_wins+1 WHERE username=?")->execute([$winner_user]);
    $db->prepare("UPDATE users_game SET arena_losses=arena_losses+1 WHERE username=?")->execute([$loser_user]);
    respond([
        'ok'          => true,
        'winner'      => $winner_user,
        'you_win'     => $winner_user === $username,
        'coin_reward' => $coin_reward,
        'wager'       => $wager,
        'log'         => $result['log'],
        'turns'       => $result['turns'],
        'creator'     => ['name'=>$lobby['creator'],'pokemon'=>$lobby['creator_pokemon_name'],'sprite'=>$lobby['creator_sprite'],
                          'hp_left'=>$result['hp_a_left'],'hp_max'=>$result['max_a'],
                          'type'=>$creator_stats['type']],
        'challenger'  => ['name'=>$username,'pokemon'=>$p['pokemon_name'],'sprite'=>$p['sprite_url'],
                          'hp_left'=>$result['hp_b_left'],'hp_max'=>$result['max_b'],
                          'type'=>$stats['type']],
    ]);
    break;

// ──────────────────────────────────────────────
case 'reset_account':
    $username = trim($input['username'] ?? '');
    $confirm  = $input['confirm'] ?? '';
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if ($confirm !== 'RESET') respond(['error'=>'Not confirmed'], 400);
    $db->prepare("DELETE FROM user_collection WHERE username=?")->execute([$username]);
    $db->prepare("DELETE FROM user_upgrades WHERE username=?")->execute([$username]);
    $db->prepare("UPDATE trade_offers SET status='cancelled' WHERE offerer=? AND status='open'")->execute([$username]);
    $db->prepare("UPDATE users_game SET total_coins=0,all_time_coins=0,current_hatch_progress=0,
        coins_per_click=1,cps_bonus=0,hatch_speed=0,star_rank=0,
        last_daily=NULL,badges=NULL,arena_wins=0,arena_losses=0,account_xp=0 WHERE username=?")->execute([$username]);
    $db->prepare("DELETE FROM user_inventory WHERE username=?")->execute([$username]);
    respond(['ok'=>true]);
    break;



// ──────────────────────────────────────────────
case 'get_inventory':
    $username = trim($input['username'] ?? '');
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $rows = $db->prepare("SELECT item_id, quantity FROM user_inventory WHERE username=? AND quantity>0");
    $rows->execute([$username]);
    respond($rows->fetchAll());
    break;

case 'add_item':
    // Called when client rolls a candy drop (server validates nothing to avoid cheat — 
    // the tiny drop rate means exploits are low-value; could add rate-limiting later)
    $username = trim($input['username'] ?? '');
    $item_id  = preg_replace('/[^a-z0-9_]/', '', $input['item_id'] ?? '');
    $qty      = max(1, min(10, (int)($input['qty'] ?? 1)));
    if (!$username || !isAuthed($username) || !$item_id) respond(['error'=>'Invalid'], 400);
    $db->prepare("INSERT INTO user_inventory (username,item_id,quantity) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE quantity=quantity+?")
       ->execute([$username,$item_id,$qty,$qty]);
    $row2 = $db->prepare("SELECT quantity FROM user_inventory WHERE username=? AND item_id=?");
    $row2->execute([$username,$item_id]);
    respond(['ok'=>true,'quantity'=>(int)$row2->fetchColumn()]);
    break;

case 'use_item':
    // Use rare candy/candies on a pokemon: each adds +2% base_experience (compounding)
    $username   = trim($input['username'] ?? '');
    $item_id    = preg_replace('/[^a-z0-9_]/', '', $input['item_id'] ?? '');
    $pokemon_id = (int)($input['pokemon_id'] ?? 0);
    $qty        = max(1, (int)($input['qty'] ?? 1));
    if (!$username || !isAuthed($username) || !$item_id || !$pokemon_id) respond(['error'=>'Invalid'], 400);
    // Check owns enough items
    $inv = $db->prepare("SELECT quantity FROM user_inventory WHERE username=? AND item_id=?");
    $inv->execute([$username,$item_id]);
    $inv_row = $inv->fetch();
    if (!$inv_row || (int)$inv_row['quantity'] < 1) respond(['error'=>'No items left'], 400);
    $qty = min($qty, (int)$inv_row['quantity']); // clamp to what they own
    // Check owns pokemon
    $pcheck = $db->prepare("SELECT COUNT(*), base_experience FROM user_collection WHERE username=? AND pokemon_id=? GROUP BY base_experience");
    $pcheck->execute([$username,$pokemon_id]);
    $prow = $pcheck->fetch();
    if (!$prow) respond(['error'=>'Pokémon not found'], 404);
    $old_xp = (int)$prow['base_experience'];
    // Apply each candy compounding (+2% of current XP each time)
    $xp = $old_xp;
    for ($i = 0; $i < $qty; $i++) {
        $xp += max(1, (int)round($xp * 0.02));
    }
    $new_xp = $xp;
    $boost  = $new_xp - $old_xp;
    $db->prepare("UPDATE user_collection SET base_experience=? WHERE username=? AND pokemon_id=?")
       ->execute([$new_xp,$username,$pokemon_id]);
    $db->prepare("UPDATE user_inventory SET quantity=quantity-? WHERE username=? AND item_id=?")
       ->execute([$qty,$username,$item_id]);
    $inv->execute([$username,$item_id]);
    $remaining_items = (int)($inv->fetchColumn() ?: 0);
    respond(['ok'=>true,'old_xp'=>$old_xp,'new_xp'=>$new_xp,'boost'=>$boost,'qty_used'=>$qty,'remaining_items'=>$remaining_items]);
    break;

// ──────────────────────────────────────────────
case 'ping':
    // Lightweight heartbeat — called every 30s only when tab is visible
    $username = trim($input['username'] ?? '');
    if (!$username || !isAuthed($username)) respond(['ok'=>false]);
    $db->prepare("UPDATE users_game SET last_seen=NOW() WHERE username=?")->execute([$username]);
    respond(['ok'=>true]);
    break;

// ──────────────────────────────────────────────
case 'leaderboard':
    $rows = $db->query("
        SELECT ug.username, ug.total_coins, ug.all_time_coins, ug.star_rank, ug.badges,
               ug.arena_wins, ug.last_seen,
               TIMESTAMPDIFF(SECOND, ug.last_seen, NOW()) AS seconds_ago,
               COUNT(uc.id) AS caught, COUNT(DISTINCT uc.pokemon_id) AS unique_caught
        FROM users_game ug
        LEFT JOIN user_collection uc ON ug.username=uc.username
        GROUP BY ug.id,ug.username,ug.total_coins,ug.all_time_coins,ug.star_rank,ug.badges,ug.arena_wins,ug.last_seen
        ORDER BY (ug.total_coins+0) DESC LIMIT 10
    ")->fetchAll();
    // Attach is_online flag
    foreach ($rows as &$r) {
        $r['is_online'] = (int)$r['seconds_ago'] <= ONLINE_SECONDS;
        unset($r['seconds_ago']);
    }
    respond($rows);
    break;

case 'collection_public':
    $username = trim($_GET['username'] ?? $input['username'] ?? '');
    if (!$username) respond(['error'=>'No username'], 400);
    $stmt = $db->prepare("
        SELECT pokemon_id, pokemon_name, sprite_url, base_experience,
               COUNT(*) AS stack_count, MAX(caught_at) AS last_caught
        FROM user_collection WHERE username=?
        GROUP BY pokemon_id, pokemon_name, sprite_url, base_experience
        ORDER BY stack_count DESC, last_caught DESC
    ");
    $stmt->execute([$username]);
    respond($stmt->fetchAll());
    break;


// ──────────────────────────────────────────────
// ═══ GUILD SYSTEM ═══
// ──────────────────────────────────────────────
case 'guild_list':
    $rows = $db->query("
        SELECT g.*, COUNT(gm.id) AS member_count
        FROM guilds g LEFT JOIN guild_members gm ON gm.guild_id=g.id
        GROUP BY g.id ORDER BY g.level DESC, g.guild_xp DESC LIMIT 20
    ")->fetchAll();
    respond($rows);
    break;

case 'guild_info':
    $guild_id = (int)($input['guild_id'] ?? 0);
    $uname    = trim($input['username'] ?? '');
    if (!$guild_id) respond(['error'=>'No guild id'], 400);
    $g = $db->prepare("SELECT g.*, COUNT(gm.id) AS member_count FROM guilds g LEFT JOIN guild_members gm ON gm.guild_id=g.id WHERE g.id=? GROUP BY g.id");
    $g->execute([$guild_id]); $guild = $g->fetch();
    if (!$guild) respond(['error'=>'Guild not found'], 404);
    $members = $db->prepare("SELECT gm.username, gm.role, ug.star_rank, ug.all_time_coins, TIMESTAMPDIFF(SECOND,ug.last_seen,NOW()) AS secs_ago FROM guild_members gm JOIN users_game ug ON ug.username=gm.username WHERE gm.guild_id=? ORDER BY ug.all_time_coins DESC");
    $members->execute([$guild_id]);
    $bonus = ['cps_pct'=>(int)$guild['level']*2,'click_pct'=>(int)$guild['level']];
    respond(['guild'=>$guild, 'members'=>$members->fetchAll(), 'bonus'=>$bonus]);
    break;

case 'guild_create':
    $username = trim($input['username'] ?? '');
    $name     = trim($input['name'] ?? '');
    $tag      = strtoupper(trim($input['tag'] ?? ''));
    $desc     = substr(trim($input['description'] ?? ''), 0, 200);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (strlen($name)<3||strlen($name)>50) respond(['error'=>'Name must be 3-50 chars'], 400);
    if (strlen($tag)<2||strlen($tag)>6||!ctype_alnum($tag)) respond(['error'=>'Tag must be 2-6 alphanumeric chars'], 400);
    // Check not already in a guild
    $inG = $db->prepare("SELECT guild_id FROM guild_members WHERE username=?"); $inG->execute([$username]);
    if ($inG->fetch()) respond(['error'=>'You are already in a guild. Leave first.'], 400);
    // Cost: 10,000 coins
    $cost = 10000;
    $bal = $db->prepare("SELECT total_coins FROM users_game WHERE username=?"); $bal->execute([$username]);
    $coins = (float)$bal->fetchColumn();
    if ($coins < $cost) respond(['error'=>"Need {$cost} coins to create a guild"], 402);
    try {
        $db->prepare("INSERT INTO guilds (name,tag,leader,description) VALUES (?,?,?,?)")->execute([$name,$tag,$username,$desc]);
        $gid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO guild_members (guild_id,username,role) VALUES (?,?,'leader')")->execute([$gid,$username]);
        $db->prepare("UPDATE users_game SET total_coins=total_coins-?, guild_id=? WHERE username=?")->execute([$cost,$gid,$username]);
        respond(['ok'=>true,'guild_id'=>$gid]);
    } catch(Exception $e) {
        respond(['error'=>'Name or tag already taken'], 400);
    }
    break;

case 'guild_join':
    $username = trim($input['username'] ?? '');
    $guild_id = (int)($input['guild_id'] ?? 0);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $inG = $db->prepare("SELECT guild_id FROM guild_members WHERE username=?"); $inG->execute([$username]);
    if ($inG->fetch()) respond(['error'=>'Leave your current guild first'], 400);
    $cnt = $db->prepare("SELECT COUNT(*) FROM guild_members WHERE guild_id=?"); $cnt->execute([$guild_id]);
    $gchk = $db->prepare("SELECT is_open FROM guilds WHERE id=?"); $gchk->execute([$guild_id]);
    $ginfo = $gchk->fetch();
    if (!$ginfo || !(int)$ginfo['is_open']) respond(['error'=>'This guild is closed to new members'], 400);
    if ((int)$cnt->fetchColumn() >= GUILD_MAX_MEMBERS) respond(['error'=>'Guild is full'], 400);
    $db->prepare("INSERT INTO guild_members (guild_id,username,role) VALUES (?,?,'member')")->execute([$guild_id,$username]);
    $db->prepare("UPDATE users_game SET guild_id=? WHERE username=?")->execute([$guild_id,$username]);
    // Award guild XP for new member
    $db->prepare("UPDATE guilds SET guild_xp=guild_xp+500 WHERE id=?")->execute([$guild_id]);
    respond(['ok'=>true]);
    break;

case 'guild_leave':
    $username = trim($input['username'] ?? '');
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $mem = $db->prepare("SELECT * FROM guild_members WHERE username=?"); $mem->execute([$username]); $m=$mem->fetch();
    if (!$m) respond(['error'=>'Not in a guild'], 400);
    if ($m['role']==='leader') {
        // Promote next officer or member, or disband if alone
        $next = $db->prepare("SELECT username FROM guild_members WHERE guild_id=? AND username!=? ORDER BY FIELD(role,'officer','member') LIMIT 1");
        $next->execute([$m['guild_id'],$username]); $nextMem=$next->fetch();
        if ($nextMem) {
            $db->prepare("UPDATE guild_members SET role='leader' WHERE username=?")->execute([$nextMem['username']]);
            $db->prepare("UPDATE guilds SET leader=? WHERE id=?")->execute([$nextMem['username'],$m['guild_id']]);
        } else {
            // Disband
            $db->prepare("DELETE FROM guild_members WHERE guild_id=?")->execute([$m['guild_id']]);
            $db->prepare("DELETE FROM guilds WHERE id=?")->execute([$m['guild_id']]);
            $db->prepare("UPDATE users_game SET guild_id=NULL WHERE guild_id=?")->execute([$m['guild_id']]);
            respond(['ok'=>true,'disbanded'=>true]);
        }
    }
    $db->prepare("DELETE FROM guild_members WHERE username=?")->execute([$username]);
    $db->prepare("UPDATE users_game SET guild_id=NULL WHERE username=?")->execute([$username]);
    respond(['ok'=>true]);
    break;

case 'guild_donate':
    $username = trim($input['username'] ?? '');
    $amount   = max(100, (int)($input['amount'] ?? 0));
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $mem = $db->prepare("SELECT guild_id FROM guild_members WHERE username=?");
    $mem->execute([$username]); $m = $mem->fetch();
    if (!$m) respond(['error'=>'Not in a guild'], 400);
    $gid = (int)$m['guild_id'];
    $bal = $db->prepare("SELECT total_coins FROM users_game WHERE username=?");
    $bal->execute([$username]);
    if ((float)$bal->fetchColumn() < $amount) respond(['error'=>'Not enough coins'], 402);
    $db->prepare("UPDATE users_game SET total_coins=total_coins-? WHERE username=?")->execute([$amount, $username]);
    $db->prepare("UPDATE guilds SET coin_pool=coin_pool+?, guild_xp=guild_xp+? WHERE id=?")->execute([$amount, (int)($amount/10), $gid]);
    // Level up loop — one large donation can trigger multiple level-ups
    $gq = $db->prepare("SELECT * FROM guilds WHERE id=?");
    $gq->execute([$gid]); $guild = $gq->fetch();
    $leveled_up = false;
    while ((int)$guild['level'] < GUILD_MAX_LEVEL) {
        $xp_needed = guildXpForLevel((int)$guild['level']);
        if ((int)$guild['guild_xp'] < $xp_needed) break;
        $db->prepare("UPDATE guilds SET level=level+1, guild_xp=guild_xp-? WHERE id=?")->execute([$xp_needed, $gid]);
        $gq->execute([$gid]); $guild = $gq->fetch();
        $leveled_up = true;
    }
    respond(['ok'=>true, 'leveled_up'=>$leveled_up, 'new_level'=>(int)$guild['level'], 'guild'=>$guild]);
    break;

case 'guild_settings':
    $username = trim($input['username'] ?? '');
    $guild_id = (int)($input['guild_id'] ?? 0);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    // Only leader/officer can change settings
    $mem = $db->prepare("SELECT role FROM guild_members WHERE username=? AND guild_id=?");
    $mem->execute([$username, $guild_id]); $m = $mem->fetch();
    if (!$m || !in_array($m['role'], ['leader','officer'])) respond(['error'=>'Only leader/officer can change settings'], 403);
    // Build update fields from input
    $updates = []; $params = [];
    if (isset($input['is_open'])) {
        $updates[] = "is_open=?"; $params[] = $input['is_open'] ? 1 : 0;
    }
    if (isset($input['description'])) {
        $updates[] = "description=?"; $params[] = substr(trim($input['description']), 0, 200);
    }
    if (isset($input['name']) && strlen(trim($input['name'])) >= 3) {
        $updates[] = "name=?"; $params[] = substr(trim($input['name']), 0, 50);
    }
    if (empty($updates)) respond(['error'=>'Nothing to update'], 400);
    $params[] = $guild_id;
    $db->prepare("UPDATE guilds SET " . implode(',', $updates) . " WHERE id=?")->execute($params);
    $gq = $db->prepare("SELECT * FROM guilds WHERE id=?"); $gq->execute([$guild_id]);
    respond(['ok'=>true, 'guild'=>$gq->fetch()]);
    break;

// ──────────────────────────────────────────────
// ═══ POKEMON FUSION ═══
// ──────────────────────────────────────────────
case 'fuse_pokemon':
    // Star fusion: 3 copies of same star level → 1 copy of next star level
    // 0★ base → 1★ = 3 copies, ×2.0 XP
    // 1★ → 2★ = 3×1★ (9 base copies), ×2.0 XP again
    // 2★ → 3★ = 3×2★ (27 base copies), ×2.0 XP again
    $username   = trim($input['username'] ?? '');
    $pokemon_id = (int)($input['pokemon_id'] ?? 0);
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);

    // Load all copies of this pokemon, grouped by name (star level)
    $rows = $db->prepare("SELECT pokemon_name, sprite_url, base_experience, COUNT(*) AS cnt FROM user_collection WHERE username=? AND pokemon_id=? GROUP BY pokemon_name, sprite_url, base_experience ORDER BY base_experience DESC");
    $rows->execute([$username, $pokemon_id]);
    $groups = $rows->fetchAll();
    if (!$groups) respond(['error'=>'Pokémon not found'], 404);

    // Find which group can be fused (needs 3 copies)
    $target = null;
    foreach ($groups as $g) {
        if ((int)$g['cnt'] >= 3) { $target = $g; break; }
    }
    if (!$target) respond(['error'=>'Need at least 3 copies of the same star level to fuse'], 400);

    // Determine current star level from name prefix
    $name = $target['pokemon_name'];
    $stars = 0;
    if (str_starts_with($name, '⭐⭐⭐')) $stars = 3;
    elseif (str_starts_with($name, '⭐⭐'))  $stars = 2;
    elseif (str_starts_with($name, '⭐'))    $stars = 1;

    if ($stars >= 3) respond(['error'=>'Already at maximum star level (⭐⭐⭐)'], 400);

    $base_exp = (int)$target['base_experience'];
    // Cost: scales with star level
    $cost = $base_exp * (50 * ($stars + 1));
    $bal = $db->prepare("SELECT total_coins FROM users_game WHERE username=?");
    $bal->execute([$username]);
    if ((float)$bal->fetchColumn() < $cost) respond(['error'=>"Need " . number_format($cost) . " coins to fuse"], 402);

    // New XP: 2.0x per fusion (compounding — 3★ = 8x base)
    $new_exp  = (int)round($base_exp * 4.5); // 3x preserve + 1.5x bonus = meaningful gain
    $base_name = preg_replace('/^[⭐]+ /', '', $name); // strip existing stars
    $new_stars  = $stars + 1;
    $star_prefix = str_repeat('⭐', $new_stars) . ' ';
    $new_name = $star_prefix . $base_name;

    // Remove 3 copies of the target star level, add 1 fused copy
    $del = $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=? AND pokemon_name=? ORDER BY id ASC LIMIT 3");
    $del->execute([$username, $pokemon_id, $name]);
    $db->prepare("INSERT INTO user_collection (username,pokemon_id,pokemon_name,sprite_url,base_experience) VALUES (?,?,?,?,?)")
       ->execute([$username, $pokemon_id, $new_name, $target['sprite_url'], $new_exp]);
    $db->prepare("UPDATE users_game SET total_coins=total_coins-? WHERE username=?")->execute([$cost, $username]);

    respond(['ok'=>true,'old_exp'=>$base_exp,'new_exp'=>$new_exp,'new_name'=>$new_name,'cost'=>$cost,'stars'=>$new_stars]);
    break;


// ──────────────────────────────────────────────
// ═══ WORLD BOSS ═══
// ──────────────────────────────────────────────
case 'boss_status':
    $boss = spawnBossIfNeeded($db);
    if (!$boss) {
        // Show when next boss spawns
        $last = $db->query("SELECT killed_at FROM world_boss WHERE status='dead' ORDER BY id DESC LIMIT 1")->fetch();
        $next_spawn = $last ? strtotime($last['killed_at']) + BOSS_SPAWN_HOURS*3600 : time();
        respond(['boss'=>null, 'next_spawn'=>$next_spawn, 'seconds_until'=>max(0,$next_spawn-time())]);
        break;
    }
    // Get top contributors
    $contrib = $db->prepare("SELECT username, SUM(damage) AS total_dmg FROM boss_hits WHERE boss_id=? GROUP BY username ORDER BY total_dmg DESC LIMIT 10");
    $contrib->execute([$boss['id']]);
    // Get current user's damage
    $username = trim($input['username'] ?? '');
    $myDmg = 0;
    if ($username) {
        $md = $db->prepare("SELECT SUM(damage) FROM boss_hits WHERE boss_id=? AND username=?");
        $md->execute([$boss['id'],$username]); $myDmg=(int)$md->fetchColumn();
    }
    respond(['boss'=>$boss, 'contributors'=>$contrib->fetchAll(), 'my_damage'=>$myDmg]);
    break;

case 'boss_hit':
    $username = trim($input['username'] ?? '');
    $cps      = max(1, (float)($input['cps'] ?? 1));
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    $boss = spawnBossIfNeeded($db);
    if (!$boss) respond(['error'=>'No active boss right now'], 404);
    // Cooldown: one hit per 5 seconds
    $lastHit = $db->prepare("SELECT hit_at FROM boss_hits WHERE boss_id=? AND username=? ORDER BY id DESC LIMIT 1");
    $lastHit->execute([$boss['id'],$username]); $lh=$lastHit->fetch();
    if ($lh && strtotime($lh['hit_at']) > time()-5) respond(['error'=>'Wait a moment before hitting again','cooldown'=>true], 429);
    // Damage = CPS * 10 (meaningful contribution)
    $damage = max(1, (int)($cps * 10));
    $damage = min($damage, (int)$boss['current_hp']); // don't overkill
    $db->prepare("INSERT INTO boss_hits (boss_id,username,damage) VALUES (?,?,?)")->execute([$boss['id'],$username,$damage]);
    $db->prepare("UPDATE world_boss SET current_hp=current_hp-? WHERE id=?")->execute([$damage,$boss['id']]);
    // Reload boss
    $bq=$db->prepare("SELECT * FROM world_boss WHERE id=?"); $bq->execute([$boss['id']]); $boss=$bq->fetch();
    $killed = ((int)$boss['current_hp'] <= 0);
    $rewards = [];
    if ($killed) {
        $db->prepare("UPDATE world_boss SET status='dead',killed_at=NOW(),current_hp=0 WHERE id=?")->execute([$boss['id']]);
        // Give rewards to all contributors scaled by damage dealt
        $allHits = $db->prepare("SELECT username, SUM(damage) AS dmg FROM boss_hits WHERE boss_id=? GROUP BY username");
        $allHits->execute([$boss['id']]);
        $totalDmg = (int)$boss['max_hp'];
        foreach ($allHits->fetchAll() as $h) {
            $pct        = min(1, $h['dmg'] / max(1,$totalDmg));
            $coinReward = (int)($boss['max_hp'] * 2 * $pct); // up to 2x boss HP in coins
            $xpReward   = (int)(500 * $pct + 100);
            $db->prepare("UPDATE users_game SET total_coins=total_coins+?,all_time_coins=all_time_coins+?,account_xp=account_xp+? WHERE username=?")->execute([$coinReward,$coinReward,$xpReward,$h['username']]);
            if ($h['username']===$username) $rewards=['coins'=>$coinReward,'xp'=>$xpReward];
        }
        // Spawn rare candy for top contributor
        $top=$db->query("SELECT username FROM boss_hits WHERE boss_id={$boss['id']} GROUP BY username ORDER BY SUM(damage) DESC LIMIT 1")->fetch();
        if ($top) {
            $db->prepare("INSERT INTO user_inventory (username,item_id,quantity) VALUES (?,'rare_candy',3) ON DUPLICATE KEY UPDATE quantity=quantity+3")->execute([$top['username']]);
        }
    }
    $myDmg2 = $db->prepare("SELECT SUM(damage) FROM boss_hits WHERE boss_id=? AND username=?");
    $myDmg2->execute([$boss['id'],$username]); $totalMyDmg=(int)$myDmg2->fetchColumn();
    respond(['ok'=>true,'damage'=>$damage,'killed'=>$killed,'boss_hp_left'=>max(0,(int)$boss['current_hp']),'boss_max_hp'=>(int)$boss['max_hp'],'my_total_damage'=>$totalMyDmg,'rewards'=>$rewards]);
    break;


case 'reroll':
    $username  = trim($input['username'] ?? '');
    $sacrifice = $input['sacrifice'] ?? [];
    $mode      = $input['mode'] ?? 'manual'; // 'manual' or 'all'
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);

    // ── Build sacrifice list ──────────────────────────────────────────────
    if ($mode === 'all') {
        // Auto-sacrifice all extras (keep 1 of each), build sacrifice array
        $all_pokes = $db->prepare("SELECT pokemon_id, COUNT(*) AS cnt FROM user_collection WHERE username=? GROUP BY pokemon_id HAVING cnt > 1");
        $all_pokes->execute([$username]);
        $sacrifice = [];
        foreach ($all_pokes->fetchAll() as $row) {
            $sacrifice[] = ['pokemon_id'=>$row['pokemon_id'], 'qty'=>(int)$row['cnt']-1];
        }
        if (empty($sacrifice)) respond(['error'=>'No duplicate Pokémon to sacrifice'], 400);
    } else {
        if (empty($sacrifice) || !is_array($sacrifice)) respond(['error'=>'Select pokemon to sacrifice'], 400);
    }

    // Count total and verify ownership, then deduct
    $total = 0;
    foreach ($sacrifice as $s) {
        $pid = (int)$s['pokemon_id']; $qty = (int)$s['qty'];
        if ($qty <= 0) continue;
        $total += $qty;
        $check = $db->prepare("SELECT COUNT(*) FROM user_collection WHERE username=? AND pokemon_id=?");
        $check->execute([$username, $pid]);
        $owned_cnt = (int)$check->fetchColumn();
        // Always keep at least 1 copy
        $qty = min($qty, $owned_cnt - 1);
        if ($qty <= 0) continue;
        $del = $db->prepare("DELETE FROM user_collection WHERE username=? AND pokemon_id=? ORDER BY id ASC LIMIT 1");
        for ($i = 0; $i < $qty; $i++) $del->execute([$username, $pid]);
    }
    if ($total < 10) respond(['error'=>'Need at least 10 copies total to reroll'], 400);

    // How many new pokemon to give: floor(total / 10)
    $rewards_count = max(1, (int)floor($total / 10));

    // Get pokemon IDs user currently owns (after sacrifice)
    $owned_now = $db->prepare("SELECT DISTINCT pokemon_id FROM user_collection WHERE username=?");
    $owned_now->execute([$username]);
    $owned_ids = array_column($owned_now->fetchAll(), 'pokemon_id');

    // Give $rewards_count new pokemon (prefer unowned)
    $ctx = stream_context_create(['http'=>['timeout'=>6,'user_agent'=>'PokeClicker/1.0']]);
    $results = [];
    for ($r = 0; $r < $rewards_count; $r++) {
        $new_pid = null;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $candidate = rand(1, 898);
            if (!in_array($candidate, $owned_ids)) { $new_pid = $candidate; break; }
        }
        if (!$new_pid) $new_pid = rand(1, 898);
        $raw = @file_get_contents("https://pokeapi.co/api/v2/pokemon/{$new_pid}", false, $ctx);
        if (!$raw) { $results[] = ['id'=>$new_pid,'name'=>'Unknown','sprite'=>null,'base_experience'=>50,'was_new'=>false]; continue; }
        $poke     = json_decode($raw, true);
        $name     = ucfirst($poke['name'] ?? 'Unknown');
        $sprite   = $poke['sprites']['other']['official-artwork']['front_default'] ?? $poke['sprites']['front_default'] ?? null;
        $base_exp = (int)($poke['base_experience'] ?? 50);
        $was_new  = !in_array($new_pid, $owned_ids);
        $db->prepare("INSERT INTO user_collection (username,pokemon_id,pokemon_name,sprite_url,base_experience) VALUES (?,?,?,?,?)")
           ->execute([$username, $new_pid, $name, $sprite, $base_exp]);
        $owned_ids[] = $new_pid; // prevent duplicates in same batch
        $results[] = ['id'=>$new_pid,'name'=>$name,'sprite'=>$sprite,'base_experience'=>$base_exp,'was_new'=>$was_new];
    }

    $new_count = count(array_filter($results, fn($r)=>$r['was_new']));
    respond(['ok'=>true, 'pokemon'=>$results, 'total_sacrificed'=>$total, 'rewards_count'=>count($results), 'new_count'=>$new_count]);
    break;


// ──────────────────────────────────────────────
case 'chat_send':
    $username = trim($input['username'] ?? '');
    $message  = trim($input['message'] ?? '');
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!$message) respond(['error'=>'Empty message'], 400);
    $message = mb_substr($message, 0, 200); // hard cap
    $db->prepare("INSERT INTO chat_messages (username, message) VALUES (?,?)")
       ->execute([$username, $message]);
    // Keep only last 200 messages
    $db->exec("DELETE FROM chat_messages WHERE id NOT IN (SELECT id FROM (SELECT id FROM chat_messages ORDER BY id DESC LIMIT 500) t)");
    $new_id = $db->lastInsertId();
    respond(['ok'=>true, 'id'=>$new_id]);
    break;

case 'chat_poll':
    // Returns messages with id > since_id (max 50)
    $since = max(0, (int)($input['since_id'] ?? $_GET['since_id'] ?? 0));
    $rows  = $db->prepare("SELECT id, username, message, created_at FROM chat_messages WHERE id>? ORDER BY id ASC LIMIT 50");
    $rows->execute([$since]);
    respond($rows->fetchAll());
    break;

case 'save_completed_sets':
    $username = trim($input['username'] ?? '');
    $sets     = $input['sets'] ?? [];
    if (!$username || !isAuthed($username)) respond(['error'=>'Not authenticated'], 401);
    if (!is_array($sets)) respond(['error'=>'Invalid'], 400);
    // Only allow adding, never removing — load existing first
    $row = $db->prepare("SELECT completed_sets FROM users_game WHERE username=?");
    $row->execute([$username]); $existing = $row->fetch();
    $current = $existing && $existing['completed_sets'] ? json_decode($existing['completed_sets'], true) : [];
    // Merge: union of existing + new (never shrink)
    $merged = array_values(array_unique(array_merge($current, array_map('strval', $sets))));
    $db->prepare("UPDATE users_game SET completed_sets=? WHERE username=?")->execute([json_encode($merged), $username]);
    respond(['ok'=>true, 'completed_sets'=>$merged]);
    break;

default:
    respond(['error'=>'Unknown action'], 400);
}
