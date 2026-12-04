<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function loadEnv(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Arquivo .env não encontrado ou sem permissão de leitura.');
    }

    $values = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = substr($line, 7);
        }
        $separator = strpos($line, '=');
        if ($separator === false) {
            continue;
        }
        $key = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            $end = strrpos($value, $quote);
            if ($end > 0) {
                $value = substr($value, 1, $end - 1);
            }
        } else {
            $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;
        }
        $values[$key] = $value;
    }
    return $values;
}

try {
    $env = loadEnv(__DIR__ . DIRECTORY_SEPARATOR . '.env');
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $required) {
        if (!isset($env[$required]) || $env[$required] === '') {
            throw new RuntimeException('Configuração obrigatória ausente no .env: ' . $required);
        }
    }
    $host = $env['DB_HOST'];
    $port = $env['DB_PORT'] ?? '3306';
    $database = $env['DB_NAME'];
    $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
    $pdo = new PDO($dsn, $env['DB_USER'], $env['DB_PASSWORD'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS skill_enhancer_state (' .
        'id TINYINT UNSIGNED NOT NULL PRIMARY KEY, ' .
        'payload JSON NOT NULL, ' .
        'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP' .
        ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        $row = $pdo->query('SELECT payload, updated_at FROM skill_enhancer_state WHERE id = 1')->fetch();
        if (!$row) {
            respond(200, ['payload' => null, 'updated_at' => null]);
        }
        $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        respond(200, ['payload' => $payload, 'updated_at' => $row['updated_at']]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        respond(405, ['error' => 'Método não permitido.']);
    }

    $raw = file_get_contents('php://input');
    try {
        $request = json_decode($raw === false ? '' : $raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        respond(400, ['error' => 'JSON inválido.']);
    }
    if (!is_array($request) || !isset($request['payload']) || !is_array($request['payload'])) {
        respond(422, ['error' => 'O campo payload deve conter o estado do aplicativo em formato JSON.']);
    }
    $payload = json_encode($request['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $statement = $pdo->prepare(
        'INSERT INTO skill_enhancer_state (id, payload) VALUES (1, :payload) ' .
        'ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = CURRENT_TIMESTAMP'
    );
    $statement->execute(['payload' => $payload]);
    $updatedAt = $pdo->query('SELECT updated_at FROM skill_enhancer_state WHERE id = 1')->fetchColumn();
    respond(200, ['ok' => true, 'updated_at' => $updatedAt]);
} catch (Throwable $e) {
    error_log('Skill Enhancer API: ' . $e->getMessage());
    respond(500, ['error' => 'Erro interno ao acessar o banco de dados.']);
}
