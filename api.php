<?php

declare(strict_types=1);

const EDIT_MINUTES = 30;
const BODY_LIMIT = 2 * 1024 * 1024;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function readBody(): array
{
    $type = trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]);
    if (strtolower($type) !== 'application/json') {
        reply(415, ['error' => '请使用 JSON 请求。']);
    }
    $raw = file_get_contents('php://input', false, null, 0, BODY_LIMIT + 1);
    if ($raw === false || strlen($raw) > BODY_LIMIT) {
        reply(413, ['error' => '数据太大，未能保存。']);
    }
    try {
        $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        reply(400, ['error' => 'JSON 格式不正确。']);
    }
    if (!is_array($body)) reply(400, ['error' => '请求格式不正确。']);
    return $body;
}

function makeDb(array $config): PDO
{
    return new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function registerUnlockAttempt(PDO $db): void
{
    // 使用实际连接地址，不信任客户端提供的代理头。
    $client = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $db->beginTransaction();
    $write = $db->prepare('INSERT INTO recite_unlock_limits (client_hash, attempts, expires_at)
        VALUES (?, 1, UTC_TIMESTAMP(3) + INTERVAL 5 MINUTE)
        ON DUPLICATE KEY UPDATE attempts = IF(expires_at <= UTC_TIMESTAMP(3), 1, LEAST(attempts + 1, 65535)),
        expires_at = IF(expires_at <= UTC_TIMESTAMP(3), UTC_TIMESTAMP(3) + INTERVAL 5 MINUTE, expires_at)');
    $write->execute([$client]);
    $read = $db->prepare('SELECT attempts FROM recite_unlock_limits WHERE client_hash = ?');
    $read->execute([$client]);
    $attempts = (int) $read->fetchColumn();
    $db->commit();
    if ($attempts > 10) reply(429, ['error' => '尝试次数过多，请等几分钟后再试。']);
}

function tokenHash(string $token, string $passwordHash): string
{
    return hash_hmac('sha256', $token, $passwordHash);
}

function requiredTokenHash(string $passwordHash): string
{
    $token = $_SERVER['HTTP_X_RECITE_TOKEN'] ?? '';
    if (!preg_match('/\A[0-9a-f]{64}\z/', $token)) {
        reply(401, ['error' => '请先输入密码解锁此页面。']);
    }
    return tokenHash($token, $passwordHash);
}

function dataError(): never
{
    reply(422, ['error' => '班级、学生或篇目数据格式无效，未能保存。']);
}

function checkedString(mixed $value, int $limit, bool $allowEmpty = false): string
{
    if (!is_string($value) || strlen($value) > $limit || (!$allowEmpty && trim($value) === '')) dataError();
    return $value;
}

function checkedList(mixed $value, int $limit): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > $limit) dataError();
    return $value;
}

function checkedId(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $value)) dataError();
    return $value;
}

function validateState(mixed $state): array
{
    if (!is_array($state)) dataError();
    $volumes = ['bx1', 'bx2', 'xbx1', 'xbx2', 'xbx3'];
    $catalogVersion = $state['catalogVersion'] ?? null;
    if (!is_int($catalogVersion) || $catalogVersion < 1) dataError();
    $passageIds = [];
    $passages = [];
    foreach (checkedList($state['passages'] ?? null, 1000) as $passage) {
        if (!is_array($passage)) dataError();
        $id = checkedId($passage['id'] ?? null);
        $volume = $passage['volume'] ?? null;
        if (isset($passageIds[$id]) || !in_array($volume, $volumes, true)) dataError();
        $passageIds[$id] = true;
        $passages[] = [
            'id' => $id,
            'title' => checkedString($passage['title'] ?? null, 1024),
            'author' => checkedString($passage['author'] ?? null, 512, true),
            'volume' => $volume,
        ];
    }
    $classes = [];
    $classIds = [];
    foreach (checkedList($state['classes'] ?? null, 100) as $class) {
        if (!is_array($class)) dataError();
        $classId = checkedId($class['id'] ?? null);
        if (isset($classIds[$classId])) dataError();
        $classIds[$classId] = true;
        $studentIds = [];
        $students = [];
        foreach (checkedList($class['students'] ?? null, 1000) as $student) {
            if (!is_array($student)) dataError();
            $id = checkedId($student['id'] ?? null);
            if (isset($studentIds[$id])) dataError();
            $studentIds[$id] = true;
            $recited = [];
            $seen = [];
            foreach (checkedList($student['recited'] ?? null, 1000) as $passageId) {
                $passageId = checkedId($passageId);
                if (!isset($passageIds[$passageId]) || isset($seen[$passageId])) dataError();
                $seen[$passageId] = true;
                $recited[] = $passageId;
            }
            $students[] = ['id' => $id, 'name' => checkedString($student['name'] ?? null, 512), 'recited' => $recited];
        }
        $classes[] = ['id' => $classId, 'name' => checkedString($class['name'] ?? null, 512), 'students' => $students];
    }
    return ['version' => 1, 'catalogVersion' => $catalogVersion, 'classes' => $classes, 'passages' => $passages];
}

function readState(PDO $db): array
{
    $row = $db->query("SELECT revision, payload, DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%s.%fZ') AS saved_at
        FROM recite_state WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('缺少初始数据库记录');
    $state = $row['payload'] === null ? null : json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
    if ($state !== null) $state['updatedAt'] = substr($row['saved_at'], 0, 23) . 'Z';
    return ['revision' => (string) $row['revision'], 'state' => $state];
}

try {
    $action = $_GET['action'] ?? 'state';
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!is_string($action) || !in_array($action, ['state', 'unlock', 'save', 'lock'], true)) {
        reply(404, ['error' => '没有此操作。']);
    }
    $expected = $action === 'state' ? 'GET' : 'POST';
    if ($method !== $expected) {
        header('Allow: ' . $expected);
        reply(405, ['error' => '请求方式不正确。']);
    }
    $configPath = __DIR__ . '/recite-config.php';
    if (!is_file($configPath) || !is_readable($configPath)) {
        reply(503, ['error' => '云端尚未配置，请检查站点目录中的 recite-config.php。']);
    }
    define('RECITE_CONFIG_ACCESS', true);
    $config = require $configPath;
    if (!is_array($config)) throw new RuntimeException('配置格式不正确');
    $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
    if (!$https && ($config['allow_http'] ?? false) !== true) {
        reply(403, ['error' => '请通过 HTTPS 打开云端看板。']);
    }
    $passwordHash = $config['edit_password_hash'] ?? '';
    if (!is_string($passwordHash) || !password_get_info($passwordHash)['algo']) {
        reply(503, ['error' => '服务器尚未设置操作密码，请联系管理员。']);
    }
    $db = makeDb($config);
    if ($action === 'state') reply(200, readState($db));

    $body = readBody();
    if ($action === 'unlock') {
        $password = $body['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 64 || str_contains($password, "\0")) {
            reply(400, ['error' => '请输入有效的操作密码。']);
        }
        registerUnlockAttempt($db);
        if (!password_verify($password, $passwordHash)) reply(401, ['error' => '密码不正确，请重试。']);
        $db->exec('DELETE FROM recite_edit_sessions WHERE expires_at <= UTC_TIMESTAMP(3) LIMIT 1000');
        $db->exec('DELETE FROM recite_unlock_limits WHERE expires_at <= UTC_TIMESTAMP(3) LIMIT 1000');
        $token = bin2hex(random_bytes(32));
        $insert = $db->prepare('INSERT INTO recite_edit_sessions (token_hash, expires_at)
            VALUES (?, UTC_TIMESTAMP(3) + INTERVAL ' . EDIT_MINUTES . ' MINUTE)');
        $insert->execute([tokenHash($token, $passwordHash)]);
        reply(200, ['token' => $token, 'expiresIn' => EDIT_MINUTES * 60]);
    }

    $hash = requiredTokenHash($passwordHash);
    if ($action === 'lock') {
        $delete = $db->prepare('DELETE FROM recite_edit_sessions WHERE token_hash = ?');
        $delete->execute([$hash]);
        reply(200, ['ok' => true]);
    }

    $session = $db->prepare('SELECT 1 FROM recite_edit_sessions WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP(3)');
    $session->execute([$hash]);
    if (!$session->fetchColumn()) reply(401, ['error' => '操作权限已失效，请重新解锁。']);
    $revision = $body['revision'] ?? null;
    if (!is_string($revision) || !preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/', $revision)) dataError();
    $payload = json_encode(validateState($body['state'] ?? null), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    // 在同一条写入语句里验证权限未到期和版本未变化，防止旧页面覆盖新记录。
    $update = $db->prepare('UPDATE recite_state AS s JOIN recite_edit_sessions AS e
        ON e.token_hash = ? AND e.expires_at > UTC_TIMESTAMP(3)
        SET s.revision = s.revision + 1, s.payload = ?, s.updated_at = UTC_TIMESTAMP(3)
        WHERE s.id = 1 AND s.revision = CAST(? AS UNSIGNED)');
    $update->execute([$hash, $payload, $revision]);
    if ($update->rowCount() !== 1) {
        $session->execute([$hash]);
        if (!$session->fetchColumn()) reply(401, ['error' => '操作权限已失效，请重新解锁。']);
        reply(409, ['error' => '其他页面已更新数据，本次修改未保存。请核对最新记录后重试。']);
    }
    reply(200, [
        'revision' => (string) ((int) $revision + 1),
        'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
} catch (Throwable $error) {
    error_log('Recite API: ' . get_class($error) . ' (' . $error->getCode() . ')');
    reply(503, ['error' => '云端服务暂不可用，请检查服务器配置和数据库。']);
}
