<?php
// Єдина точка входу для всього нового функціоналу: POST JSON {"action": "...", ...}
set_time_limit(120);
session_start();
header("Content-Type: application/json; charset=UTF-8");

function out($code, $arr) { http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
set_exception_handler(function ($e) { error_log($e); out(500, ["success" => false, "message" => "Помилка сервера. Спробуй ще раз."]); });
require_once __DIR__ . "/database.php";   // створює $conn
function login_required() {
    if (empty($_SESSION["user_id"])) out(401, ["success" => false, "message" => "Увійди в акаунт, щоб користуватися цією функцією"]);
    return (int)$_SESSION["user_id"];
}
// ---------- Гостьовий режим: спробувати AI без входу ----------
// Гість має 3 запити (пояснення, конспект, питання) + 1 пробну генерацію тесту або карток за сесію.
// Ліміт рахує сервер у сесії; додатково — запобіжник за IP (у БД лише хеш IP) і загальний денний ліміт на всіх гостей.
const GUEST_FREE = 3;           // текстових запитів на сесію
const GUEST_DEMO = 1;           // пробна генерація тесту або флеш-карток
const GUEST_MODES = ["explain", "summary", "ask"];
const GUEST_IP_DAY = 12;        // запобіжник: максимум запитів з однієї IP за добу (на випадок очищення cookies)
const GUEST_FEEDBACK_IP_DAY = 3; // нових відгуків від гостей з однієї IP за добу (захист таблиці ratings)
const GUEST_DAY_TOTAL = 150;    // на всіх гостей за добу (захист безкоштовного ліміту Gemini)
const GUEST_LIMIT_MSG = "Сподобалось? Зареєструйся, щоб продовжити — це безкоштовно.";
function guest_ip_hash() { return hash("sha256", ($_SERVER["REMOTE_ADDR"] ?? "") . "|ai-study-assistant"); }
function guest_status() {
    return ["guest_left" => max(0, GUEST_FREE - (int)($_SESSION["guest_ai"] ?? 0)),
            "guest_demo_left" => max(0, GUEST_DEMO - (int)($_SESSION["guest_demo"] ?? 0))];
}
// Хто робить AI-запит: користувач (id) або гість (0). $kind: "text" або "demo" (тест/картки)
function ai_user($conn, $kind, $mode = "") {
    if (!empty($_SESSION["user_id"])) return (int)$_SESSION["user_id"];
    if ($kind === "text" && !in_array($mode, GUEST_MODES, true))
        out(401, ["success" => false, "need_login" => true, "message" => "План навчання і підготовка до іспиту доступні після входу."]);
    $g = guest_status();
    if (($kind === "demo" ? $g["guest_demo_left"] : $g["guest_left"]) <= 0)
        out(403, ["success" => false, "need_login" => true] + $g + ["message" => GUEST_LIMIT_MSG]);
    $h = guest_ip_hash();
    $st = $conn->prepare("SELECT cnt FROM guest_usage WHERE ip_hash = ? AND day = CURDATE()");
    $st->bind_param("s", $h); $st->execute();
    $byIp = (int)($st->get_result()->fetch_row()[0] ?? 0);
    $total = (int)$conn->query("SELECT COALESCE(SUM(cnt), 0) FROM guest_usage WHERE day = CURDATE()")->fetch_row()[0];
    if ($byIp >= GUEST_IP_DAY || $total >= GUEST_DAY_TOTAL)
        out(429, ["success" => false, "need_login" => true, "message" => "Гостьові запити на сьогодні закінчились. Зареєструйся, щоб продовжити — це безкоштовно."]);
    return 0;
}
// Зараховуємо лише успішний запит гостя; повертаємо, скільки лишилося
function guest_count($conn, $kind) {
    $h = guest_ip_hash();
    $st = $conn->prepare("INSERT INTO guest_usage (ip_hash, day, cnt) VALUES (?, CURDATE(), 1) ON DUPLICATE KEY UPDATE cnt = cnt + 1");
    $st->bind_param("s", $h); $st->execute();
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();   // сесію закрив throttle() — відкриваємо, щоб записати лічильник
    $key = $kind === "demo" ? "guest_demo" : "guest_ai";
    $_SESSION[$key] = (int)($_SESSION[$key] ?? 0) + 1;
    $g = guest_status();
    session_write_close();
    return $g;
}

function throttle() {   // захист ключа: не частіше ніж раз на 3 секунди
    $now = microtime(true);
    if (isset($_SESSION["last_ai"]) && $now - $_SESSION["last_ai"] < 3) out(429, ["success" => false, "message" => "Зачекай кілька секунд і спробуй ще раз"]);
    $_SESSION["last_ai"] = $now;
    session_write_close();   // звільняємо сесію: поки AI думає, інші запити користувача не чекають
}
function openai($system, $user, $json = false, $max = 2500, $images = []) {   // універсальний виклик AI: OpenAI, Gemini або Groq (OpenAI-сумісний формат); $images — data:image/...;base64 (фото розв'язку)
    $cfg = require __DIR__ . "/config.php";
    $providers = [   // адреса API, модель за замовчуванням, назва ключа в config.php
        "openai" => ["https://api.openai.com/v1/chat/completions", "gpt-4o-mini", "openai_key"],
        "gemini" => ["https://generativelanguage.googleapis.com/v1beta/openai/chat/completions", "gemini-flash-lite-latest", "gemini_key"],
        "groq"   => ["https://api.groq.com/openai/v1/chat/completions", "llama-3.3-70b-versatile", "groq_key"],
    ];
    $prov = $cfg["provider"] ?? "openai";
    if (!isset($providers[$prov])) $prov = "openai";
    [$url, $defModel, $keyName] = $providers[$prov];
    $key = $cfg[$keyName] ?? "";
    $model = $cfg[$prov . "_model"] ?? ($prov === "openai" ? ($cfg["model"] ?? $defModel) : $defModel);
    if (empty($key)) out(500, ["success" => false, "message" => "На сервері не налаштований API-ключ"]);
    $content = $user;
    if ($images) {   // текст + зображення в одному повідомленні (моделі з «зором»: Gemini, gpt-4o-mini)
        if ($prov === "groq") out(400, ["success" => false, "message" => "Перевірка фото працює лише з Gemini або OpenAI (див. config.php)."]);
        $content = [["type" => "text", "text" => $user]];
        foreach ($images as $img) $content[] = ["type" => "image_url", "image_url" => ["url" => $img]];
    }
    $payload = ["model" => $model,
        "messages" => [["role" => "system", "content" => $system], ["role" => "user", "content" => $content]]];
    if ($prov === "openai") $payload["max_completion_tokens"] = $max;
    else $payload["max_tokens"] = $prov === "gemini" ? $max * 4 : $max;   // Gemini витрачає частину токенів на «роздуми»
    if ($json) $payload["response_format"] = ["type" => "json_object"];
    // Модель + резервна: якщо основна перевантажена (503) або недоступна (404) — пробуємо легшу
    $models = [$model];
    if ($prov === "gemini" && !isset($cfg["gemini_model"])) $models[] = "gemini-3.1-flash-lite";
    $t0 = microtime(true);
    foreach ($models as $m) {
        $payload["model"] = $m;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json", "Authorization: Bearer " . $key],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        $raw = curl_exec($ch); $st = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($raw !== false && $st === 200) break;
        if (!in_array($st, [503, 404]) || microtime(true) - $t0 > 12) break;   // інші помилки або вже довго — не повторюємо
    }
    if ($raw === false || $st !== 200) { error_log("AI($prov) $st $err: " . substr((string)$raw, 0, 300));
        $r = (string)$raw;
        if ($st === 429 && strpos($r, "insufficient_quota") !== false) $msg = "На API-ключі закінчився баланс. Поповни рахунок або перемкнись на інший сервіс у config.php.";
        elseif ($st === 429) $msg = "Вичерпано ліміт запитів до AI. Спробуй за хвилину (або завтра, якщо скінчився денний ліміт).";
        elseif ($st === 503) $msg = "AI зараз перевантажений. Спробуй ще раз за хвилину.";
        elseif ($st === 0) $msg = "AI відповідає занадто довго. Спробуй коротшу тему або ще раз.";
        elseif ($st === 401 || $st === 403 || ($st === 400 && stripos($r, "API key") !== false)) $msg = "Недійсний API-ключ. Перевір config.php.";
        else $msg = "AI зараз недоступний. Спробуй ще раз.";
        $resp = ["success" => false, "message" => $msg];
        if (in_array($_SERVER["SERVER_NAME"] ?? "", ["localhost", "127.0.0.1"])) $resp["debug"] = "$prov {$payload['model']} $st $err " . substr($r, 0, 400);   // деталі лише локально
        out(502, $resp); }
    $d = json_decode($raw, true);
    $text = $d["choices"][0]["message"]["content"] ?? "";
    if ($json) $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text));   // деякі моделі обгортають JSON у ```
    return $text;
}

// Текст обраних матеріалів користувача (до MAX_MATERIALS), який додається до запиту в AI як контекст.
// Приймає material_ids: [1, 2, ...] (або старе поле material_id). Обсяг тексту ділиться порівну між матеріалами.
const MAX_MATERIALS = 5;
const MATERIAL_CHARS = 24000;
function material_context($conn, $uid, $in) {
    $ids = is_array($in["material_ids"] ?? null) ? $in["material_ids"] : [$in["material_id"] ?? 0];
    $ids = array_slice(array_values(array_unique(array_filter(array_map("intval", $ids), fn($x) => $x > 0))), 0, MAX_MATERIALS);
    if (!$ids) return "";
    $st = $conn->prepare("SELECT name, content FROM study_materials WHERE id = ? AND user_id = ?");
    $mats = [];
    foreach ($ids as $mid) {
        $st->bind_param("ii", $mid, $uid); $st->execute();
        if ($m = $st->get_result()->fetch_assoc()) $mats[] = $m;
    }
    if (!$mats) out(404, ["success" => false, "message" => "Матеріал не знайдено"]);
    $GLOBALS["mat_names"] = implode(", ", array_column($mats, "name"));   // для назви запису в історії
    $share = intdiv(MATERIAL_CHARS, count($mats));
    $txt = "\n\n--- Навчальні матеріали користувача (спирайся насамперед на них" . (count($mats) > 1 ? ", поєднуй інформацію з усіх" : "") . ") ---";
    foreach ($mats as $m) $txt .= "\n\n### Матеріал «" . $m["name"] . "»\n" . mb_substr($m["content"], 0, $share);
    return $txt;
}

// Історія навчання: кожна успішна відповідь AI користувача зберігається автоматично (до HISTORY_MAX останніх)
const HISTORY_MAX = 200;
function save_history($conn, $uid, $mode, $title, $level, $content) {
    $title = mb_substr($title !== "" ? $title : "Без назви", 0, 255);
    $st = $conn->prepare("INSERT INTO study_history (user_id, mode, title, level, content) VALUES (?,?,?,?,?)");
    $st->bind_param("issss", $uid, $mode, $title, $level, $content); $st->execute();
    $id = $st->insert_id;
    $st = $conn->prepare("DELETE FROM study_history WHERE user_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM study_history WHERE user_id = ? ORDER BY id DESC LIMIT " . HISTORY_MAX . ") t)");
    $st->bind_param("ii", $uid, $uid); $st->execute();
    return $id;
}

// ---------- План навчання із завданнями ----------
const PASS_SCORE = 60;   // з якого балу завдання зараховується
function plan_stats($tasks) {   // загальний відсоток і відсоток по кожній темі
    $topics = [];
    foreach ($tasks as $t) {
        $k = $t["topic"];
        $topics[$k] = $topics[$k] ?? ["topic" => $k, "done" => 0, "total" => 0, "scores" => []];
        $topics[$k]["total"]++;
        if ($t["status"] === "done") { $topics[$k]["done"]++; $topics[$k]["scores"][] = (int)$t["score"]; }
    }
    $done = count(array_filter($tasks, fn($t) => $t["status"] === "done"));
    $list = array_values(array_map(fn($x) => ["topic" => $x["topic"], "done" => $x["done"], "total" => $x["total"],
        "percent" => (int)round($x["done"] / $x["total"] * 100),
        "avg_score" => $x["scores"] ? (int)round(array_sum($x["scores"]) / count($x["scores"])) : null], $topics));
    return ["done" => $done, "total" => count($tasks), "percent" => $tasks ? (int)round($done / count($tasks) * 100) : 0, "topics" => $list];
}
function plan_load($conn, $uid, $pid) {   // план з усіма завданнями; $pid = 0 — останній план користувача
    if ($pid > 0) {
        $st = $conn->prepare("SELECT id, title, level, created_at FROM study_plans WHERE id = ? AND user_id = ?");
        $st->bind_param("ii", $pid, $uid);
    } else {
        $st = $conn->prepare("SELECT id, title, level, created_at FROM study_plans WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $st->bind_param("i", $uid);
    }
    $st->execute(); $p = $st->get_result()->fetch_assoc();
    if (!$p) return null;
    $st = $conn->prepare("SELECT id, day, focus, topic, title, task, status, score, attempts, answer, feedback FROM plan_tasks WHERE plan_id = ? ORDER BY day, id");
    $st->bind_param("i", $p["id"]); $st->execute();
    $p["tasks"] = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach ($p["tasks"] as &$t) { $t["id"] = (int)$t["id"]; $t["day"] = (int)$t["day"]; $t["score"] = $t["score"] === null ? null : (int)$t["score"]; $t["attempts"] = (int)$t["attempts"]; }
    unset($t);
    $p["id"] = (int)$p["id"]; $p["stats"] = plan_stats($p["tasks"]);
    return $p;
}

// Додає зовнішній ключ user_id → Users(id) ON DELETE CASCADE, якщо його немає.
// Спершу прибирає «осиротілі» рядки видалених користувачів — інакше MySQL не дасть створити ключ.
function ensure_user_fk($conn, $table) {
    $st = $conn->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'user_id' AND REFERENCED_TABLE_NAME = 'Users'");
    $st->bind_param("s", $table); $st->execute();
    if ((int)$st->get_result()->fetch_row()[0] > 0) return;
    try {
        $conn->query("DELETE FROM `$table` WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM Users)");
        $conn->query("ALTER TABLE `$table` ADD CONSTRAINT `fk_{$table}_user` FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE");
    } catch (mysqli_sql_exception $e) { error_log("FK $table: " . $e->getMessage()); }   // сайт працює далі навіть без ключа
}

// Довантажує відсутню колонку або розширює закоротку — щоб стара структура БД не ламала код
function col_info($conn, $table, $col) {
    $st = $conn->prepare("SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->bind_param("ss", $table, $col); $st->execute();
    return $st->get_result()->fetch_assoc();
}
function ensure_column($conn, $table, $col, $def, $minLen = 0) {
    $c = col_info($conn, $table, $col);
    if (!$c) $conn->query("ALTER TABLE `$table` ADD COLUMN `$col` $def");
    elseif ($minLen && $c["len"] !== null && (int)$c["len"] < $minLen) $conn->query("ALTER TABLE `$table` MODIFY `$col` $def");
}

// Таблиці створюються автоматично (один раз за сесію)
if (($_SESSION["schema_v"] ?? 0) < 11) {
    foreach ([
        "CREATE TABLE IF NOT EXISTS Users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS collections (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(120) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (user_id)) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS flashcards (id INT AUTO_INCREMENT PRIMARY KEY, collection_id INT NOT NULL, topic VARCHAR(255) NOT NULL, front TEXT NOT NULL, back TEXT NOT NULL, hint TEXT NULL, emoji VARCHAR(32) NULL, mnemonic TEXT NULL, image_query VARCHAR(120) NULL, FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS quiz_results (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, topic VARCHAR(255) NULL, correct INT NOT NULL, total INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (user_id), FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS ratings (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, is_guest TINYINT(1) NOT NULL DEFAULT 0, stars TINYINT NOT NULL, comment VARCHAR(500) NOT NULL DEFAULT '', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_user (user_id), FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS study_materials (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(255) NOT NULL, content MEDIUMTEXT NOT NULL, pages INT NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (user_id), FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS guest_usage (ip_hash CHAR(64) NOT NULL, day DATE NOT NULL, cnt INT NOT NULL DEFAULT 0, PRIMARY KEY (ip_hash, day)) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS study_history (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, mode VARCHAR(16) NOT NULL, title VARCHAR(255) NOT NULL, level VARCHAR(16) NOT NULL DEFAULT 'medium', content MEDIUMTEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (user_id, id), FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS study_plans (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, title VARCHAR(255) NOT NULL, level VARCHAR(16) NOT NULL DEFAULT 'medium', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (user_id), FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS plan_tasks (id INT AUTO_INCREMENT PRIMARY KEY, plan_id INT NOT NULL, day INT NOT NULL, focus VARCHAR(255) NOT NULL DEFAULT '', topic VARCHAR(120) NOT NULL, title VARCHAR(255) NOT NULL, task TEXT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'todo', score INT NULL, attempts INT NOT NULL DEFAULT 0, answer TEXT NULL, feedback TEXT NULL, updated_at TIMESTAMP NULL, INDEX (plan_id), FOREIGN KEY (plan_id) REFERENCES study_plans(id) ON DELETE CASCADE) CHARACTER SET utf8mb4",
        "CREATE TABLE IF NOT EXISTS guest_feedback (ip_hash CHAR(64) NOT NULL, day DATE NOT NULL, cnt INT NOT NULL DEFAULT 0, PRIMARY KEY (ip_hash, day)) CHARACTER SET utf8mb4",
    ] as $sql) $conn->query($sql);
    // приведення старих версій таблиць до структури, яку використовує код
    ensure_column($conn, "collections", "name", "VARCHAR(120) NOT NULL", 120);
    ensure_column($conn, "flashcards", "topic", "VARCHAR(255) NOT NULL DEFAULT ''");
    ensure_column($conn, "flashcards", "hint", "TEXT NULL");
    ensure_column($conn, "flashcards", "emoji", "VARCHAR(32) NULL", 32);
    ensure_column($conn, "flashcards", "mnemonic", "TEXT NULL");
    ensure_column($conn, "flashcards", "image_query", "VARCHAR(120) NULL");
    ensure_column($conn, "flashcards", "anim_query", "VARCHAR(120) NULL");   // пошук анімованої GIF-схеми процесу
    // Зовнішні ключі на Users для таблиць, створених старими версіями без них (знайдено тестом каскадного видалення)
    foreach (["study_materials", "quiz_results", "ratings", "study_history", "study_plans"] as $t) ensure_user_fk($conn, $t);
    if (!col_info($conn, "ratings", "is_guest")) {   // фідбек від гостей: user_id = NULL, is_guest = 1
        $conn->query("ALTER TABLE ratings MODIFY user_id INT NULL");
        $conn->query("ALTER TABLE ratings ADD COLUMN is_guest TINYINT(1) NOT NULL DEFAULT 0 AFTER user_id");
    }
    $_SESSION["schema_v"] = 11;
}

$in = json_decode(file_get_contents("php://input"), true) ?: [];
$action = $in["action"] ?? "";
// Альтернативний виклик для Swagger/OpenAPI: POST api.php/<дія>, напр. api.php/login
if ($action === "" && !empty($_SERVER["PATH_INFO"])) $action = trim($_SERVER["PATH_INFO"], "/");
if ($_SERVER["REQUEST_METHOD"] !== "POST") out(405, ["success" => false, "message" => "Метод не дозволений"]);

switch ($action) {
case "register": {
    $name = mb_substr(trim($in["name"] ?? ""), 0, 100); $email = trim($in["email"] ?? ""); $pass = (string)($in["password"] ?? "");
    if ($name === "" || $email === "" || $pass === "") out(400, ["success" => false, "message" => "Заповніть усі поля"]);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(400, ["success" => false, "message" => "Некоректна електронна пошта"]);
    if (strlen($pass) < 8) out(400, ["success" => false, "message" => "Пароль має містити мінімум 8 символів"]);
    $st = $conn->prepare("SELECT id FROM Users WHERE email = ?");
    $st->bind_param("s", $email); $st->execute();
    if ($st->get_result()->num_rows > 0) out(409, ["success" => false, "message" => "Ця електронна пошта вже зареєстрована"]);
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    $st = $conn->prepare("INSERT INTO Users (name, email, password) VALUES (?,?,?)");
    $st->bind_param("sss", $name, $email, $hash); $st->execute();
    out(201, ["success" => true, "message" => "Реєстрація успішна", "user_id" => $st->insert_id]);
}

case "login": {
    $email = trim($in["email"] ?? ""); $pass = (string)($in["password"] ?? "");
    if ($email === "" || $pass === "") out(400, ["success" => false, "message" => "Заповніть усі поля"]);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(400, ["success" => false, "message" => "Некоректна електронна пошта"]);
    $st = $conn->prepare("SELECT id, name, email, password FROM Users WHERE email = ?");
    $st->bind_param("s", $email); $st->execute();
    $u = $st->get_result()->fetch_assoc();
    if (!$u || !password_verify($pass, $u["password"])) out(401, ["success" => false, "message" => "Неправильна електронна пошта або пароль"]);
    session_regenerate_id(true);
    $_SESSION["user_id"] = (int)$u["id"]; $_SESSION["user_name"] = $u["name"]; $_SESSION["user_email"] = $u["email"];
    out(200, ["success" => true, "message" => "Вхід успішний", "user" => ["id" => (int)$u["id"], "name" => $u["name"], "email" => $u["email"]]]);
}

case "me":
    if (empty($_SESSION["user_id"])) out(200, ["logged_in" => false, "guest_free" => GUEST_FREE] + guest_status());
    out(200, ["logged_in" => true, "user" => ["id" => $_SESSION["user_id"], "name" => $_SESSION["user_name"], "email" => $_SESSION["user_email"]]]);

case "logout":
    $_SESSION = []; session_destroy();
    out(200, ["success" => true]);

case "ai": {   // explain | summary | quiz | plan | exam | ask
    $mode = $in["mode"] ?? "";
    $uid = ai_user($conn, $mode === "quiz" ? "demo" : "text", $mode);   // користувач або гість із безкоштовними запитами
    $topic = trim($in["topic"] ?? "");
    $levelKey = in_array($in["level"] ?? "", ["beginner", "medium", "advanced"], true) ? $in["level"] : "medium";
    $level = ["beginner" => "початковий", "medium" => "середній", "advanced" => "просунутий"][$in["level"] ?? ""] ?? "середній";
    $mat = material_context($conn, $uid, $in);
    if (($topic === "" && $mat === "") || mb_strlen($topic) > 1500) out(400, ["success" => false, "message" => "Впиши тему або запитання чи обери матеріал"]);
    $title = mb_substr($topic !== "" ? $topic : ($GLOBALS["mat_names"] ?? ""), 0, 255);   // назва запису в історії
    if ($topic === "") $topic = "Опрацюй увесь навчальний матеріал нижче";
    throttle();
    $base = "Ти AI-репетитор для студентів. Відповідай українською, чітко й структуровано, без вступів. Форматуй відповідь у Markdown: короткі заголовки через ##, списки через «-» або нумерацію, ключові терміни **жирним**, код — у блоках ```. Без таблиць. Формули, рівняння, дроби, степені, індекси, корені й грецькі літери пиши ЛИШЕ в LaTeX: у рядку — \$...\$, важливу формулу — окремим рядком \$\$...\$\$ (напр. \$E = mc^2\$, \$\$x = \\frac{-b \\pm \\sqrt{b^2 - 4ac}}{2a}\$\$). Ніколи не пиши формули звичайним текстом через ^, _, sqrt() чи /. Назви таблиць, полів, функцій, змінних коду й SQL пиши в `...`, а не в LaTeX. Після формули поясни, що означає кожна змінна. Рівень складності: $level.";
    $prompts = [
        "explain" => "$base Поясни тему простими словами з прикладами та аналогіями.",
        "summary" => "$base Зроби стислий конспект теми: ключові поняття, тези, формули (якщо є), короткий підсумок.",
        "plan"    => "$base Якщо додано навчальний матеріал — побудуй план саме за його розділами. Склади персональний план навчання на 2 тижні по днях для предметів/теми користувача: цілі, що вивчати, скільки часу, як перевіряти себе.",
        "exam"    => "$base Підготуй користувача до іспиту: найімовірніші питання, ключові відповіді, типові помилки, порядок повторення за 3 дні.",
        "ask"     => "$base Дай точну відповідь на запитання користувача й за потреби короткий приклад.",
    ];
    if ($mode === "quiz") {
        // Кількість питань: 5/10/15 на вибір; «авто» — за рівнем (початковий 5, середній 10, просунутий 15). Гість — 5.
        $lv = $in["level"] ?? "medium";
        $auto = ["beginner" => 5, "medium" => 10, "advanced" => 15][$lv] ?? 10;
        $n = in_array((int)($in["count"] ?? 0), [5, 10, 15], true) ? (int)$in["count"] : $auto;
        if (!$uid) $n = 5;
        $style = [
            "beginner" => "Питання прості: впізнати визначення, базовий факт чи термін. Неправильні варіанти явно відрізняються від правильного. Пояснення — просто і з прикладом.",
            "medium"   => "Питання на розуміння і застосування: приклади, причини й наслідки, порівняння. Неправильні варіанти правдоподібні.",
            "advanced" => "Питання складні: аналіз ситуацій, задачі, винятки, порівняння близьких понять, типові помилки. Неправильні варіанти дуже правдоподібні (поширені хибні уявлення). Без питань на просте запам'ятовування.",
        ][$lv] ?? "";
        $sys = "$base Створи тест рівно з $n питань за темою, без повторів, від легших до складніших. $style Відповідай ЛИШЕ JSON: {\"questions\":[{\"q\":\"...\",\"options\":[\"A\",\"B\",\"C\",\"D\"],\"correct\":0,\"explanation\":\"...\"}]}, де correct — індекс правильного варіанта (0-3); правильна відповідь стоїть на різних позиціях.";
        $d = json_decode(openai($sys, "Тема: $topic$mat", true, 400 * $n + 600), true);
        $qs = array_values(array_filter($d["questions"] ?? [], fn($x) => !empty($x["q"]) && count($x["options"] ?? []) === 4 && isset($x["correct"]) && $x["correct"] >= 0 && $x["correct"] <= 3));
        if (!$qs) out(502, ["success" => false, "message" => "Не вдалося створити тест. Спробуй ще раз."]);
        $hid = $uid ? save_history($conn, $uid, "quiz", $title, $levelKey, json_encode($qs, JSON_UNESCAPED_UNICODE)) : 0;
        out(200, ["success" => true, "questions" => $qs, "history_id" => $hid] + ($uid ? [] : guest_count($conn, "demo")));
    }
    if (!isset($prompts[$mode])) out(400, ["success" => false, "message" => "Невідома дія"]);
    $text = trim(openai($prompts[$mode], $topic . $mat, false, 2000));
    $hid = $uid ? save_history($conn, $uid, $mode, $title, $levelKey, $text) : 0;
    out(200, ["success" => true, "text" => $text, "history_id" => $hid] + ($uid ? [] : guest_count($conn, "text")));
}

case "flashcards": {
    $uid = ai_user($conn, "demo");
    $topic = trim($in["topic"] ?? "");
    $level = in_array($in["level"] ?? "", ["beginner", "medium", "advanced"]) ? $in["level"] : "medium";
    $count = max(4, min(16, (int)($in["count"] ?? 10)));
    $mat = material_context($conn, $uid, $in);
    if (($topic === "" && $mat === "") || mb_strlen($topic) > 500) out(400, ["success" => false, "message" => "Вкажи тему на головній сторінці"]);
    throttle();
    $sys = <<<TXT
Ти створюєш навчальні флеш-картки. Відповідай ЛИШЕ валідним JSON-об'єктом.
Формат: {"title":"коротка назва набору","cards":[{"front":"...","back":"...","hint":"...","emoji":"1-3 емодзі","mnemonic":"...","image_query":"...","anim_query":"..."}]}
Правила:
- Підбери тип карток під тему: визначення/терміни; слова іноземної мови (front — слово, back — переклад українською + приклад речення); формули (front — назва, back — формула та пояснення змінних); тези/дати/факти.
- Пиши українською, крім слів іноземної мови.
- mnemonic — яскрава, смішна або візуальна асоціація для запам'ятовування (1-2 речення).
- emoji — сцена-асоціація з емодзі.
- image_query — ТОЧНА англійська назва статті Вікіпедії, ілюстрація якої допоможе зрозуміти картку: орган, структура, предмет, тварина, рослина, явище, процес, прилад, місце, історична особа, графік чи схема (напр. "Mitochondrion", "Hippocampus", "Photosynthesis", "Ohm's law", "Normal distribution"). Заповнюй майже завжди; для абстрактного поняття бери найближчий наочний предмет чи схему. Порожній рядок — лише якщо жодна картинка не допоможе.
- anim_query — якщо поняття є процесом, рухом чи змінами в часі (серцебиття, мітоз, потенціал дії, хвиля, сортування, орбіта, механізм), дай англійський пошуковий запит для анімованої GIF-схеми на Wikimedia Commons, 2-4 слова (напр. "action potential propagation", "mitosis", "bubble sort"). Інакше порожній рядок.
- hint — коротка підказка без розкриття відповіді.
- Формули, рівняння, степені, індекси, дроби й грецькі літери пиши ЛИШЕ в LaTeX між \$...\$ (напр. "\$F = ma\$", "\$\\frac{a}{b}\$"); у JSON екрануй зворотну скісну риску (\\\\).
TXT;
    $d = json_decode(openai($sys, "Тема: $topic\nРівень: $level\nКількість карток: $count$mat", true, 4000), true);
    if (!$d || empty($d["cards"]) || !is_array($d["cards"])) out(502, ["success" => false, "message" => "Не вдалося розібрати відповідь AI. Спробуй ще раз."]);
    $cards = [];
    foreach ($d["cards"] as $c) {
        if (empty($c["front"]) || empty($c["back"])) continue;
        $cards[] = ["front" => (string)$c["front"], "back" => (string)$c["back"], "hint" => (string)($c["hint"] ?? ""),
            "emoji" => (string)($c["emoji"] ?? ""), "mnemonic" => (string)($c["mnemonic"] ?? ""), "image_query" => (string)($c["image_query"] ?? ""), "anim_query" => (string)($c["anim_query"] ?? "")];
    }
    out(200, ["success" => true, "title" => (string)($d["title"] ?? $topic), "cards" => $cards] + ($uid ? [] : guest_count($conn, "demo")));
}

case "col_list": {
    $uid = login_required();
    $st = $conn->prepare("SELECT c.id, c.name, COUNT(f.id) AS cards FROM collections c LEFT JOIN flashcards f ON f.collection_id = c.id WHERE c.user_id = ? GROUP BY c.id ORDER BY c.created_at DESC");
    $st->bind_param("i", $uid); $st->execute();
    out(200, ["success" => true, "collections" => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
}

case "col_get": {
    $uid = login_required(); $cid = (int)($in["collection_id"] ?? 0);
    $st = $conn->prepare("SELECT name FROM collections WHERE id = ? AND user_id = ?");
    $st->bind_param("ii", $cid, $uid); $st->execute();
    $col = $st->get_result()->fetch_assoc();
    if (!$col) out(404, ["success" => false, "message" => "Колекцію не знайдено"]);
    $st = $conn->prepare("SELECT front, back, hint, emoji, mnemonic, image_query, anim_query FROM flashcards WHERE collection_id = ? ORDER BY id");
    $st->bind_param("i", $cid); $st->execute();
    out(200, ["success" => true, "title" => $col["name"], "cards" => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
}

case "col_save": {
    $uid = login_required();
    $cards = $in["cards"] ?? []; $topic = mb_substr(trim($in["topic"] ?? ""), 0, 255);
    $cid = (int)($in["collection_id"] ?? 0); $newName = mb_substr(trim($in["new_name"] ?? ""), 0, 120);
    if (!is_array($cards) || !$cards || count($cards) > 50) out(400, ["success" => false, "message" => "Немає карток для збереження"]);
    if ($cid === 0) {
        if ($newName === "") out(400, ["success" => false, "message" => "Введи назву колекції"]);
        $st = $conn->prepare("SELECT id FROM collections WHERE user_id = ? AND name = ?");   // така назва вже є — додаємо картки в неї
        $st->bind_param("is", $uid, $newName); $st->execute();
        $ex = $st->get_result()->fetch_assoc();
        if ($ex) $cid = (int)$ex["id"];
        else {
            $st = $conn->prepare("INSERT INTO collections (user_id, name) VALUES (?, ?)");
            $st->bind_param("is", $uid, $newName); $st->execute(); $cid = $st->insert_id;
        }
    } else {
        $st = $conn->prepare("SELECT id FROM collections WHERE id = ? AND user_id = ?");
        $st->bind_param("ii", $cid, $uid); $st->execute();
        if (!$st->get_result()->fetch_assoc()) out(404, ["success" => false, "message" => "Колекцію не знайдено"]);
    }
    $st = $conn->prepare("INSERT INTO flashcards (collection_id, topic, front, back, hint, emoji, mnemonic, image_query, anim_query) VALUES (?,?,?,?,?,?,?,?,?)");
    foreach ($cards as $c) {
        $f = (string)($c["front"] ?? ""); $b = (string)($c["back"] ?? ""); $h = (string)($c["hint"] ?? "");
        $e = mb_substr((string)($c["emoji"] ?? ""), 0, 32); $m = (string)($c["mnemonic"] ?? ""); $q = mb_substr((string)($c["image_query"] ?? ""), 0, 120); $aq = mb_substr((string)($c["anim_query"] ?? ""), 0, 120);
        if ($f === "" || $b === "") continue;
        $st->bind_param("issssssss", $cid, $topic, $f, $b, $h, $e, $m, $q, $aq); $st->execute();
    }
    out(200, ["success" => true, "collection_id" => $cid]);
}

case "col_delete": {
    $uid = login_required(); $cid = (int)($in["collection_id"] ?? 0);
    $st = $conn->prepare("DELETE FROM collections WHERE id = ? AND user_id = ?");
    $st->bind_param("ii", $cid, $uid); $st->execute();
    out(200, ["success" => true]);
}

case "mat_list": {
    $uid = login_required();
    $st = $conn->prepare("SELECT id, name, pages, CHAR_LENGTH(content) AS chars, created_at FROM study_materials WHERE user_id = ? ORDER BY created_at DESC");
    $st->bind_param("i", $uid); $st->execute();
    out(200, ["success" => true, "materials" => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
}

case "mat_save": {   // текст витягується з PDF у браузері, сюди приходить уже готовий текст
    $uid = login_required();
    $name = mb_substr(trim($in["name"] ?? ""), 0, 255); $content = trim((string)($in["content"] ?? ""));
    $pages = max(0, (int)($in["pages"] ?? 0));
    if ($name === "" || mb_strlen($content) < 20) out(400, ["success" => false, "message" => "У файлі не знайдено тексту"]);
    if (mb_strlen($content) > 300000) out(413, ["success" => false, "message" => "Файл завеликий: максимум близько 300 000 символів тексту"]);
    $st = $conn->prepare("SELECT COUNT(*) AS n FROM study_materials WHERE user_id = ?");
    $st->bind_param("i", $uid); $st->execute();
    if ($st->get_result()->fetch_assoc()["n"] >= 30) out(400, ["success" => false, "message" => "Можна зберігати до 30 матеріалів. Видали непотрібні."]);
    $st = $conn->prepare("INSERT INTO study_materials (user_id, name, content, pages) VALUES (?,?,?,?)");
    $st->bind_param("issi", $uid, $name, $content, $pages); $st->execute();
    out(201, ["success" => true, "material_id" => $st->insert_id]);
}

case "plan_create": {   // AI складає план із конкретних завдань по днях; кожне завдання потім перевіряє AI
    $uid = login_required();
    $topic = trim($in["topic"] ?? "");
    $levelKey = in_array($in["level"] ?? "", ["beginner", "medium", "advanced"], true) ? $in["level"] : "medium";
    $level = ["beginner" => "початковий", "medium" => "середній", "advanced" => "просунутий"][$levelKey];
    $mat = material_context($conn, $uid, $in);
    if (($topic === "" && $mat === "") || mb_strlen($topic) > 500) out(400, ["success" => false, "message" => "Впиши предмети чи тему або обери матеріал"]);
    $title = mb_substr($topic !== "" ? $topic : ($GLOBALS["mat_names"] ?? ""), 0, 255);
    throttle();
    $sys = <<<TXT
Ти AI-репетитор. Склади персональний план навчання українською. Відповідай ЛИШЕ валідним JSON:
{"title":"коротка назва плану","days":[{"day":1,"focus":"що вивчаємо цього дня","tasks":[{"topic":"...","title":"...","task":"..."}]}]}
Правила:
- 7–14 днів залежно від обсягу; 1–3 завдання на день; загалом 10–24 завдання; від простого до складного, наприкінці — повторення.
- topic — коротка назва теми (2–4 слова), однакова для всіх завдань однієї теми; 3–8 різних тем на план.
- title — коротка назва завдання (до 8 слів).
- task — конкретне завдання, яке вимагає ПИСЬМОВОЇ відповіді, що її можна перевірити: пояснити своїми словами, розв'язати задачу з умовою й числами, навести власні приклади, порівняти поняття, написати код чи SQL-запит, знайти помилку. Не тест із варіантами і не «прочитай/повтори». 1–3 речення, без готової відповіді.
- Рівень складності: $level. Якщо додано навчальні матеріали — будуй план за їхніми розділами.
- Формули пиши в LaTeX між \$...\$; у JSON екрануй зворотну скісну риску. Назви таблиць, полів, функцій і код пиши в `...`, не в \$...\$.
TXT;
    for ($try = 0; $try < 2; $try++) {
        $d = json_decode(openai($sys, "Що вчу: " . ($topic !== "" ? $topic : "навчальні матеріали нижче") . $mat, true, 6000), true);
        if (!empty($d["days"])) break;
    }
    $rows = [];
    foreach (($d["days"] ?? []) as $day) {
        $dn = max(1, min(60, (int)($day["day"] ?? 0)));
        foreach (($day["tasks"] ?? []) as $t) {
            if (empty($t["title"]) || empty($t["task"])) continue;
            $rows[] = [$dn, mb_substr((string)($day["focus"] ?? ""), 0, 255), mb_substr((string)($t["topic"] ?? "Загальне"), 0, 120), mb_substr((string)$t["title"], 0, 255), (string)$t["task"]];
        }
    }
    if (count($rows) < 3) out(502, ["success" => false, "message" => "Не вдалося скласти план. Спробуй ще раз."]);
    $rows = array_slice($rows, 0, 40);
    $ptitle = mb_substr(trim((string)($d["title"] ?? "")) ?: $title, 0, 255);
    $conn->begin_transaction();
    $st = $conn->prepare("INSERT INTO study_plans (user_id, title, level) VALUES (?,?,?)");
    $st->bind_param("iss", $uid, $ptitle, $levelKey); $st->execute(); $pid = $st->insert_id;
    $st = $conn->prepare("INSERT INTO plan_tasks (plan_id, day, focus, topic, title, task) VALUES (?,?,?,?,?,?)");
    foreach ($rows as [$dn, $focus, $tp, $tt, $tk]) { $st->bind_param("iissss", $pid, $dn, $focus, $tp, $tt, $tk); $st->execute(); }
    $conn->commit();
    save_history($conn, $uid, "plan", $ptitle, $levelKey, json_encode(["plan_id" => $pid]));
    out(200, ["success" => true, "plan" => plan_load($conn, $uid, $pid)]);
}

case "plan_add_task": {   // власне завдання (напр. з домашки) — AI перевірить його так само; без плану створюється план «Мої завдання»
    $uid = login_required();
    $pid = (int)($in["plan_id"] ?? 0);
    $tt = mb_substr(trim((string)($in["title"] ?? "")), 0, 255); $tk = trim((string)($in["task"] ?? ""));
    $tp = mb_substr(trim((string)($in["topic"] ?? "")), 0, 120) ?: "Мої завдання";
    if (mb_strlen($tk) < 5) out(400, ["success" => false, "message" => "Впиши умову завдання"]);
    if (mb_strlen($tk) > 5000) out(400, ["success" => false, "message" => "Умова задовга: максимум 5000 символів"]);
    if ($tt === "") $tt = mb_strimwidth(preg_replace('/\s+/u', " ", $tk), 0, 60, "…");
    if ($pid > 0) {
        $st = $conn->prepare("SELECT id FROM study_plans WHERE id = ? AND user_id = ?");
        $st->bind_param("ii", $pid, $uid); $st->execute();
        if (!$st->get_result()->fetch_assoc()) out(404, ["success" => false, "message" => "План не знайдено"]);
    } else {
        $lv = in_array($in["level"] ?? "", ["beginner", "medium", "advanced"], true) ? $in["level"] : "medium";
        $pt = "Мої завдання";
        $st = $conn->prepare("INSERT INTO study_plans (user_id, title, level) VALUES (?,?,?)");
        $st->bind_param("iss", $uid, $pt, $lv); $st->execute(); $pid = $st->insert_id;
    }
    $st = $conn->prepare("INSERT INTO plan_tasks (plan_id, day, focus, topic, title, task) VALUES (?, 0, 'Мої завдання', ?, ?, ?)");
    $st->bind_param("isss", $pid, $tp, $tt, $tk); $st->execute();
    out(200, ["success" => true, "task_id" => $st->insert_id, "plan" => plan_load($conn, $uid, $pid)]);
}

case "plan_get": {   // id = 0 — останній план
    $uid = login_required();
    out(200, ["success" => true, "plan" => plan_load($conn, $uid, (int)($in["id"] ?? 0))]);
}

case "plan_list": {
    $uid = login_required();
    $st = $conn->prepare("SELECT p.id, p.title, p.created_at, COUNT(t.id) AS total, COALESCE(SUM(t.status = 'done'), 0) AS done FROM study_plans p LEFT JOIN plan_tasks t ON t.plan_id = p.id WHERE p.user_id = ? GROUP BY p.id ORDER BY p.id DESC LIMIT 50");
    $st->bind_param("i", $uid); $st->execute();
    out(200, ["success" => true, "plans" => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
}

case "plan_delete": {
    $uid = login_required(); $pid = (int)($in["id"] ?? 0);
    $st = $conn->prepare("DELETE FROM study_plans WHERE id = ? AND user_id = ?");
    $st->bind_param("ii", $pid, $uid); $st->execute();
    out(200, ["success" => true]);
}

case "plan_check": {   // AI перевіряє письмову відповідь на завдання плану і ставить бал 0–100
    $uid = login_required();
    $tid = (int)($in["task_id"] ?? 0); $answer = trim((string)($in["answer"] ?? ""));
    // Фото чи скани розв'язку (до 4), стиснені в браузері до JPEG; саме зображення в БД не зберігаємо
    $images = array_values(array_filter((array)($in["images"] ?? []), fn($x) => is_string($x) && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $x) && strlen($x) < 3500000));
    if (count($images) > 4) out(400, ["success" => false, "message" => "Можна додати до 4 фото"]);
    if (mb_strlen($answer) < 5 && !$images) out(400, ["success" => false, "message" => "Напиши відповідь або додай фото чи файл із розв'язком"]);
    if (mb_strlen($answer) > 20000) out(400, ["success" => false, "message" => "Відповідь задовга: максимум 20 000 символів разом із файлами"]);
    $st = $conn->prepare("SELECT t.id, t.plan_id, t.topic, t.title, t.task, t.status, t.score, p.level FROM plan_tasks t JOIN study_plans p ON p.id = t.plan_id WHERE t.id = ? AND p.user_id = ?");
    $st->bind_param("ii", $tid, $uid); $st->execute();
    $t = $st->get_result()->fetch_assoc();
    if (!$t) out(404, ["success" => false, "message" => "Завдання не знайдено"]);
    $level = ["beginner" => "початковий", "medium" => "середній", "advanced" => "просунутий"][$t["level"]] ?? "середній";
    throttle();
    $sys = <<<TXT
Ти уважний і доброзичливий викладач. Перевір письмову відповідь студента на навчальне завдання. Рівень студента: $level.
Оціни від 0 до 100: правильність змісту, повнота відповіді на всі частини завдання, розуміння (а не загальні слова). Зараховується від 60 балів.
Відповідай ЛИШЕ JSON: {"score":0,"feedback":"..."}
feedback — 2–5 речень українською, звертайся на «ти» і без роду (не «впорався/впоралася», а «тобі вдалося», «ти показуєш»): що зроблено добре; що неправильно або пропущено і як виправити. Якщо менше 60 — дай підказку, але не готову відповідь. Формули — у LaTeX між \$...\$ (у JSON екрануй зворотну скісну риску); назви таблиць, полів і код — у `...`, не в LaTeX.
Якщо відповідь не стосується завдання або порожня за змістом — score 0.
Якщо до відповіді додано фото чи скани (зокрема рукописний розв'язок) — уважно прочитай їх і оцінюй разом із текстом; якщо щось нечитабельно, скажи про це у feedback. Якщо додано файли з кодом — перевір, чи код правильний і чи розв'язує завдання.
TXT;
    $note = $images ? "\n\n[До відповіді додано фото/скани: " . count($images) . "]" : "";
    for ($try = 0; $try < 2; $try++) {   // модель зрідка повертає не-JSON — тоді одна повторна спроба
        $d = json_decode(openai($sys, "Тема: {$t["topic"]}\nЗавдання: {$t["title"]}. {$t["task"]}\n\nВідповідь студента:\n" . ($answer !== "" ? $answer : "(лише фото)") . $note, true, 1500, $images), true);
        if (is_array($d) && isset($d["score"])) break;
    }
    $answer = trim($answer . $note);
    if (!is_array($d) || !isset($d["score"])) out(502, ["success" => false, "message" => "Не вдалося перевірити. Спробуй ще раз."]);
    $score = max(0, min(100, (int)$d["score"])); $feedback = trim((string)($d["feedback"] ?? ""));
    $passed = $score >= PASS_SCORE;
    // зараховане завдання лишається зарахованим; зберігаємо найкращий бал
    $status = ($passed || $t["status"] === "done") ? "done" : "retry";
    $best = max($score, (int)$t["score"]);
    $st = $conn->prepare("UPDATE plan_tasks SET status = ?, score = ?, attempts = attempts + 1, answer = ?, feedback = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
    $st->bind_param("sissi", $status, $best, $answer, $feedback, $tid); $st->execute();
    $plan = plan_load($conn, $uid, (int)$t["plan_id"]);
    out(200, ["success" => true, "score" => $score, "passed" => $passed, "feedback" => $feedback, "plan" => $plan]);
}

case "hist_list": {   // історія навчання: останні записи (з пошуком за назвою)
    $uid = login_required();
    $q = "%" . addcslashes(mb_substr(trim($in["q"] ?? ""), 0, 100), "%_\\") . "%";
    $st = $conn->prepare("SELECT id, mode, title, level, created_at FROM study_history WHERE user_id = ? AND title LIKE ? ORDER BY id DESC LIMIT " . HISTORY_MAX);
    $st->bind_param("is", $uid, $q); $st->execute();
    out(200, ["success" => true, "items" => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
}
case "hist_get": {
    $uid = login_required(); $hid = (int)($in["id"] ?? 0);
    $st = $conn->prepare("SELECT id, mode, title, level, content, created_at FROM study_history WHERE id = ? AND user_id = ?");
    $st->bind_param("ii", $hid, $uid); $st->execute();
    $h = $st->get_result()->fetch_assoc();
    if (!$h) out(404, ["success" => false, "message" => "Запис не знайдено"]);
    if ($h["mode"] === "quiz") { $h["questions"] = json_decode($h["content"], true); unset($h["content"]); }
    out(200, ["success" => true, "item" => $h]);
}
case "hist_delete": {
    $uid = login_required(); $hid = (int)($in["id"] ?? 0);
    $st = $conn->prepare("DELETE FROM study_history WHERE id = ? AND user_id = ?");
    $st->bind_param("ii", $hid, $uid); $st->execute();
    out(200, ["success" => true]);
}

case "mat_delete": {
    $uid = login_required(); $mid = (int)($in["material_id"] ?? 0);
    $st = $conn->prepare("DELETE FROM study_materials WHERE id = ? AND user_id = ?");
    $st->bind_param("ii", $mid, $uid); $st->execute();
    out(200, ["success" => true]);
}

case "progress_save":
case "progress_get": {
    $uid = login_required();
    if ($action === "progress_save") {
        $total = (int)($in["total"] ?? 0); $correct = (int)($in["correct"] ?? 0);
        if ($total < 1 || $total > 50 || $correct < 0 || $correct > $total) out(400, ["success" => false, "message" => "Некоректний результат"]);
        $topic = mb_substr(trim($in["topic"] ?? ""), 0, 255);
        $st = $conn->prepare("INSERT INTO quiz_results (user_id, topic, correct, total) VALUES (?,?,?,?)");
        $st->bind_param("isii", $uid, $topic, $correct, $total); $st->execute();
    }
    $st = $conn->prepare("SELECT COUNT(*) AS tests, COALESCE(AVG(correct / total * 100), 0) AS avg FROM quiz_results WHERE user_id = ?");
    $st->bind_param("i", $uid); $st->execute(); $r = $st->get_result()->fetch_assoc();
    $plan = plan_load($conn, $uid, (int)($in["plan_id"] ?? 0));   // прогрес за планом навчання і по темах
    out(200, ["success" => true, "tests" => (int)$r["tests"], "average" => (int)round($r["avg"]),
        "plan" => $plan ? ["id" => $plan["id"], "title" => $plan["title"]] + $plan["stats"] : null]);
}

case "rating_save":
case "rating_get": {   // фідбек можна залишити і без входу; у таблиці ratings видно, чи це гість (is_guest = 1)
    $uid = (int)($_SESSION["user_id"] ?? 0);
    if ($action === "rating_save") {
        $stars = (int)($in["stars"] ?? 0); $comment = mb_substr(trim($in["comment"] ?? ""), 0, 500);
        if ($stars < 1 || $stars > 5) out(400, ["success" => false, "message" => "Обери оцінку від 1 до 5"]);
        if ($uid) {
            $st = $conn->prepare("INSERT INTO ratings (user_id, is_guest, stars, comment) VALUES (?,0,?,?) ON DUPLICATE KEY UPDATE stars = VALUES(stars), comment = VALUES(comment), created_at = CURRENT_TIMESTAMP");
            $st->bind_param("iis", $uid, $stars, $comment); $st->execute();
        } else {   // гість: один відгук на сесію, повторне надсилання оновлює його
            $gid = (int)($_SESSION["guest_rating_id"] ?? 0);
            if ($gid) {
                $st = $conn->prepare("UPDATE ratings SET stars = ?, comment = ?, created_at = CURRENT_TIMESTAMP WHERE id = ? AND is_guest = 1");
                $st->bind_param("isi", $stars, $comment, $gid); $st->execute();
            } else {   // новий відгук від гостя: не більше GUEST_FEEDBACK_IP_DAY з однієї IP за добу
                $h = guest_ip_hash();
                $st = $conn->prepare("SELECT cnt FROM guest_feedback WHERE ip_hash = ? AND day = CURDATE()");
                $st->bind_param("s", $h); $st->execute();
                if ((int)($st->get_result()->fetch_row()[0] ?? 0) >= GUEST_FEEDBACK_IP_DAY)
                    out(429, ["success" => false, "message" => "Дякуємо, відгуків на сьогодні вже достатньо. Спробуй завтра або увійди в акаунт."]);
                $st = $conn->prepare("INSERT INTO guest_feedback (ip_hash, day, cnt) VALUES (?, CURDATE(), 1) ON DUPLICATE KEY UPDATE cnt = cnt + 1");
                $st->bind_param("s", $h); $st->execute();
                $st = $conn->prepare("INSERT INTO ratings (user_id, is_guest, stars, comment) VALUES (NULL,1,?,?)");
                $st->bind_param("is", $stars, $comment); $st->execute();
                $_SESSION["guest_rating_id"] = $st->insert_id;
            }
        }
    }
    // Відгуки інших людей не віддаються: їх бачить лише адміністратор у базі даних (таблиця ratings)
    $mine = null;
    if ($uid) {
        $st = $conn->prepare("SELECT stars, comment FROM ratings WHERE user_id = ?");
        $st->bind_param("i", $uid); $st->execute(); $mine = $st->get_result()->fetch_assoc();
    } elseif (!empty($_SESSION["guest_rating_id"])) {
        $gid = (int)$_SESSION["guest_rating_id"];
        $st = $conn->prepare("SELECT stars, comment FROM ratings WHERE id = ? AND is_guest = 1");
        $st->bind_param("i", $gid); $st->execute(); $mine = $st->get_result()->fetch_assoc();
    }
    if ($mine) $mine["stars"] = (int)$mine["stars"];
    out(200, ["success" => true, "mine" => $mine]);
}

default:
    out(400, ["success" => false, "message" => "Невідома дія"]);
}
