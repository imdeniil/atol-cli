#!/usr/bin/php
<?php
/**
 * CLI для работы с чеками ATOL Online.
 *
 * Интерактивный режим:
 *   php atol_cli.php             Интерактивный TUI (стрелки, Enter)
 *   php atol_cli.php --days=14   Период за 14 дней
 *
 * Неинтерактивный режим (для скриптов и нейросетей):
 *   php atol_cli.php accounts list                          Список аккаунтов
 *   php atol_cli.php accounts add --name=X --lk-login=X ... Добавить аккаунт
 *   php atol_cli.php receipts [--type=all|sell|refund|need_refund] [--days=30] [--account=0]
 *   php atol_cli.php detail <UUID> [--account=0]            Детали чека
 *   php atol_cli.php refund <UUID> [--account=0]            Отправить возврат
 *   php atol_cli.php status <UUID> [--account=0]            Проверить статус
 *
 * В неинтерактивном режиме вывод — JSON в stdout, ошибки — в stderr.
 */

$opts = getopt('', ['days:', 'help']);

if (isset($opts['help'])) {
    echo "Использование:\n";
    echo "  php atol_cli.php             Интерактивный режим\n";
    echo "  php atol_cli.php --days=14   Период за N дней (по умолч. 30)\n\n";
    echo "Навигация: ↑↓ выбор, Enter подтвердить, q/Esc назад\n\n";
    echo "Аккаунты сохраняются в зашифрованном виде в .atol_accounts.enc\n";
    exit(0);
}

$days          = (int)($opts['days'] ?? 30);
$token         = null;
$lk_cookies    = null;
$lk_date_start = null;
$lk_date_end   = null;
$api_url       = null;
$login         = null;
$password      = null;
$group_code    = null;

$script_dir    = __DIR__;
$accounts_file = $script_dir . '/.atol_accounts.enc';
$state_file    = $script_dir . '/.atol_cli.state.json';

// ===================== NON-INTERACTIVE CLI =====================

if (isset($argv[1]) && !in_array($argv[1], ['--days', '--help'], true)) {
    cli_main($argv, $argc);
    exit(0);
}

/**
 * Неинтерактивный режим — все команды выводят JSON в stdout.
 */
function cli_main($argv, $argc)
{
    global $script_dir, $accounts_file, $state_file;
    global $token, $lk_cookies, $api_url, $login, $password, $group_code;

    $command = $argv[1] ?? '';

    switch ($command) {
        case 'accounts':
            $sub = $argv[2] ?? '';
            if ($sub === 'list') {
                $accounts = load_accounts();
                $out = [];
                foreach ($accounts as $i => $acc) {
                    $out[] = [
                        'index'   => $i,
                        'name'    => $acc['name'],
                        'lk_login'=> $acc['lk_login'],
                        'is_test' => $acc['is_test'] ?? false,
                    ];
                }
                cli_output(['accounts' => $out]);
            } elseif ($sub === 'add') {
                $p = cli_parse_args($argv, 3);
                if (empty($p['name']) || empty($p['lk-login']) || empty($p['lk-pass']) || empty($p['api-login']) || empty($p['api-pass']) || empty($p['group'])) {
                    cli_error('Missing required params: --name, --lk-login, --lk-pass, --api-login, --api-pass, --group');
                }
                $accounts = load_accounts();
                $accounts[] = [
                    'name'        => $p['name'],
                    'lk_login'    => $p['lk-login'],
                    'lk_password' => $p['lk-pass'],
                    'login'       => $p['api-login'],
                    'password'    => $p['api-pass'],
                    'group_code'  => $p['group'],
                    'is_test'     => isset($p['test']),
                ];
                save_accounts($accounts);
                cli_output(['status' => 'ok', 'index' => count($accounts) - 1, 'name' => $p['name']]);
            } else {
                cli_error('Unknown accounts subcommand. Use: list, add');
            }
            break;

        case 'receipts':
            $p = cli_parse_args($argv, 2);
            $type    = $p['type'] ?? 'all';
            $days    = (int)($p['days'] ?? 30);
            $acc_idx = (int)($p['account'] ?? 0);
            $format  = $p['format'] ?? 'json';

            $account = cli_get_account($acc_idx);
            $cookies = lk_auth($account['lk_login'], $account['lk_password']);
            if (!$cookies) cli_error('LK auth failed');

            $journal = lk_fetch_journal($cookies, $days);
            if ($journal === null) cli_error('Failed to fetch journal');

            $state = load_state($state_file);
            $receipts = load_receipts_from_api($journal, $state);
            $filtered = filter_receipts($receipts, $type);

            $out = [];
            foreach ($filtered as $item) {
                $r = $item['receipt'];
                $out[] = [
                    'uuid'        => $r['uuid'],
                    'external_id' => $r['external_id'],
                    'doc_type'    => $r['doc_type'],
                    'status'      => $r['status'],
                    'sum'         => $r['sum'],
                    'timestamp'   => $r['timestamp'],
                    'email'       => $r['email'],
                    'phone'       => $r['phone'],
                    'has_refund'  => $r['has_refund'],
                ];
            }

            if ($format === 'table') {
                foreach ($out as $r) {
                    echo "{$r['doc_type']} | {$r['status']} | {$r['sum']} руб. | {$r['external_id']}" . ($r['has_refund'] ? ' [возврат]' : '') . "\n";
                }
            } else {
                cli_output(['count' => count($out), 'receipts' => $out]);
            }
            break;

        case 'detail':
            $uuid = $argv[2] ?? '';
            if (!$uuid) cli_error('Usage: detail <UUID>');
            $p = cli_parse_args($argv, 3);
            $acc_idx = (int)($p['account'] ?? 0);

            $account = cli_get_account($acc_idx);
            $cookies = lk_auth($account['lk_login'], $account['lk_password']);
            if (!$cookies) cli_error('LK auth failed');

            // Сначала получим журнал для дат
            $journal = lk_fetch_journal($cookies, 90);
            if ($journal === null) cli_error('Failed to fetch journal for date range');

            $detail = lk_fetch_detail($cookies, $uuid);
            if (!$detail) cli_error("Receipt {$uuid} not found");

            cli_output($detail);
            break;

        case 'refund':
            $uuid = $argv[2] ?? '';
            if (!$uuid) cli_error('Usage: refund <UUID>');
            $p = cli_parse_args($argv, 3);
            $acc_idx = (int)($p['account'] ?? 0);

            $account = cli_get_account($acc_idx);
            cli_setup_api($account);

            $cookies = lk_auth($account['lk_login'], $account['lk_password']);
            if (!$cookies) cli_error('LK auth failed');
            $lk_cookies = $cookies;

            // Загрузить журнал чтобы получить датарендж
            $journal = lk_fetch_journal($cookies, 90);
            if ($journal === null) cli_error('Failed to fetch journal');

            $detail = lk_fetch_detail($cookies, $uuid);
            if (!$detail) cli_error("Receipt {$uuid} not found");

            // Найти external_id из журнала
            $external_id = '';
            foreach ($journal as $item) {
                if ($item['uuid'] === $uuid) {
                    $external_id = $item['externalId'] ?? '';
                    break;
                }
            }

            // Подготовить receipt для возврата
            $json_req = lk_detail_to_json_req($detail, $external_id);

            $t = atol_auth();
            if (!$t) cli_error('API auth failed');

            $refund_ext_id = 'refund_' . $external_id . '_' . time();
            $refund_body = [
                'timestamp'   => date('d.m.Y H:i:s'),
                'external_id' => $refund_ext_id,
                'receipt'     => $json_req['receipt'],
            ];

            $url = "{$api_url}/{$group_code}/sell_refund/?token={$token}";
            $result = atol_request($url, $refund_body, 'POST', $token);

            if ($result && !empty($result['uuid'])) {
                // Сохранить в state
                $state = load_state($state_file);
                $prefix = get_order_prefix($external_id);
                if ($prefix) {
                    $state['refunds'][$prefix] = [
                        'uuid'            => $result['uuid'],
                        'status'          => $result['status'],
                        'ext_id'          => $refund_ext_id,
                        'original_ext_id' => $external_id,
                        'sent_at'         => date('Y-m-d H:i:s'),
                    ];
                    save_state($state_file, $state);
                }
                cli_output([
                    'status'      => 'ok',
                    'uuid'        => $result['uuid'],
                    'refund_status' => $result['status'],
                    'external_id' => $refund_ext_id,
                ]);
            } elseif ($result && !empty($result['error'])) {
                cli_error('ATOL error: ' . ($result['error']['text'] ?? 'unknown'));
            } else {
                cli_error('No response from ATOL');
            }
            break;

        case 'status':
            $uuid = $argv[2] ?? '';
            if (!$uuid) cli_error('Usage: status <UUID>');
            $p = cli_parse_args($argv, 3);
            $acc_idx = (int)($p['account'] ?? 0);

            $account = cli_get_account($acc_idx);
            cli_setup_api($account);

            $t = atol_auth();
            if (!$t) cli_error('API auth failed');

            $url = "{$api_url}/{$group_code}/report/{$uuid}?token={$token}";
            $result = atol_request($url, null, 'GET', $token);

            if (!$result) cli_error('No response from ATOL');
            cli_output($result);
            break;

        case 'help':
        case '--help':
        case '-h':
            cli_help();
            break;

        default:
            cli_error("Unknown command: {$command}. Use: accounts, receipts, detail, refund, status, help");
    }
    exit(0);
}

function cli_output($data)
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

function cli_error($msg)
{
    fwrite(STDERR, json_encode(['error' => $msg]) . "\n");
    exit(1);
}

function cli_get_account($index)
{
    $accounts = load_accounts();
    if (empty($accounts)) cli_error('No accounts configured. Use: php atol_cli.php accounts add ...');
    if (!isset($accounts[$index])) cli_error("Account index {$index} not found. Available: 0-" . (count($accounts) - 1));
    return $accounts[$index];
}

function cli_setup_api($account)
{
    global $api_url, $login, $password, $group_code;
    $login      = $account['login'];
    $password   = $account['password'];
    $group_code = $account['group_code'];
    $is_test    = $account['is_test'] ?? false;
    $api_url    = $is_test
        ? 'https://testonline.atol.ru/possystem/v5'
        : 'https://online.atol.ru/possystem/v5';
}

function cli_help()
{
    echo "ATOL CLI — неинтерактивный режим\n\n";
    echo "Команды:\n";
    echo "  accounts list                                    Список аккаунтов\n";
    echo "  accounts add --name=X --lk-login=X --lk-pass=X   Добавить аккаунт\n";
    echo "             --api-login=X --api-pass=X --group=X [--test]\n";
    echo "  receipts [--type=all|sell|refund|need_refund]    Список чеков\n";
    echo "           [--days=30] [--account=0] [--format=json|table]\n";
    echo "  detail <UUID> [--account=0]                      Детали чека\n";
    echo "  refund <UUID> [--account=0]                      Отправить возврат\n";
    echo "  status <UUID> [--account=0]                      Статус по UUID\n";
    echo "  help                                             Эта справка\n\n";
    echo "Вывод: JSON в stdout, ошибки — JSON в stderr.\n";
    exit(0);
}

/**
 * Парсинг --key=value аргументов из массива argv начиная с указанного индекса.
 */
function cli_parse_args($argv, $start)
{
    $opts = [];
    $count = count($argv);
    for ($i = $start; $i < $count; $i++) {
        $arg = $argv[$i];
        if (strpos($arg, '--') === 0) {
            $body = substr($arg, 2);
            $eq = strpos($body, '=');
            if ($eq !== false) {
                $opts[substr($body, 0, $eq)] = substr($body, $eq + 1);
            } else {
                $opts[$body] = true; // flag (--test)
            }
        }
    }
    return $opts;
}

// ===================== TERMINAL =====================

register_shutdown_function(function () {
    system('stty icanon echo 2>/dev/null');
    echo "\033[?25h";
});

function enable_raw()
{
    system('stty -icanon -echo 2>/dev/null');
    echo "\033[?25l";
}

function disable_raw()
{
    system('stty icanon echo 2>/dev/null');
    echo "\033[?25h";
}

function read_key()
{
    $c = fread(STDIN, 1);
    if ($c === false || $c === '') return 'QUIT';

    if (ord($c) === 27) {
        $r = [STDIN]; $w = null; $e = null;
        if (stream_select($r, $w, $e, 0, 50000) > 0) {
            $c2 = fread(STDIN, 1);
            if ($c2 === '[') {
                $r = [STDIN]; $w = null; $e = null;
                if (stream_select($r, $w, $e, 0, 50000) > 0) {
                    $c3 = fread(STDIN, 1);
                    if ($c3 === 'A') return 'UP';
                    if ($c3 === 'B') return 'DOWN';
                }
            }
        }
        return 'ESC';
    }

    if ($c === "\n" || $c === "\r") return 'ENTER';
    if ($c === 'q' || $c === 'Q') return 'QUIT';
    return $c;
}

function clear_screen()
{
    echo "\033[2J\033[H";
}

function color($text, $code)
{
    return "\033[{$code}m{$text}\033[0m";
}

function menu_select($title, $items, $header = '', $selected = 0)
{
    if (empty($items)) return -1;
    $count = count($items);
    if ($selected >= $count) $selected = 0;

    enable_raw();

    while (true) {
        clear_screen();
        echo color("=== {$title} ===", '1;36') . "\n";

        if ($header !== '') {
            echo "\n{$header}\n";
        }

        echo "\n";
        foreach ($items as $i => $item) {
            if ($i === $selected) {
                echo "  " . color("▸ ", '1;36') . $item . "\n";
            } else {
                echo "    {$item}\n";
            }
        }

        echo "\n  " . color("↑↓", '90') . " навигация  "
            . color("Enter", '90') . " выбор  "
            . color("q", '90') . " назад\n";

        $key = read_key();
        switch ($key) {
            case 'UP':
                $selected = ($selected - 1 + $count) % $count;
                break;
            case 'DOWN':
                $selected = ($selected + 1) % $count;
                break;
            case 'ENTER':
                disable_raw();
                return $selected;
            case 'QUIT':
            case 'ESC':
                disable_raw();
                return -1;
        }
    }
}

function wait_any_key()
{
    echo "\n  " . color("[Enter]", '90') . " — продолжить\n";
    enable_raw();
    while (true) {
        $key = read_key();
        if (in_array($key, ['ENTER', 'QUIT', 'ESC'])) break;
    }
    disable_raw();
}

function prompt_input($text)
{
    disable_raw();
    echo $text;
    return trim(fgets(STDIN));
}

/**
 * Ввод пароля с отображением звёздочек.
 */
function prompt_password($text)
{
    disable_raw();
    echo $text;
    system('stty -echo 2>/dev/null');

    $pass = '';
    // Read char-by-char to show stars
    system('stty -icanon 2>/dev/null');
    while (true) {
        $c = fread(STDIN, 1);
        if ($c === "\n" || $c === "\r") {
            echo "\n";
            break;
        }
        if (ord($c) === 127 || ord($c) === 8) { // Backspace
            if (strlen($pass) > 0) {
                $pass = substr($pass, 0, -1);
                echo "\x08 \x08"; // erase last *
            }
            continue;
        }
        if (ord($c) < 32) continue; // skip control chars
        $pass .= $c;
        echo '*';
    }

    system('stty icanon echo 2>/dev/null');
    return $pass;
}

// ===================== ENCRYPTION =====================

function get_encryption_key()
{
    return hash('sha256', php_uname('n') . get_current_user() . 'atol_cli_v1', true);
}

function encrypt_data($data)
{
    $key = get_encryption_key();
    $iv = openssl_random_pseudo_bytes(16);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    $encrypted = openssl_encrypt($json, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $encrypted);
}

function decrypt_data($encoded)
{
    $key = get_encryption_key();
    $raw = base64_decode($encoded);
    if ($raw === false || strlen($raw) < 17) return null;
    $iv = substr($raw, 0, 16);
    $encrypted = substr($raw, 16);
    $json = openssl_decrypt($encrypted, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    if ($json === false) return null;
    return json_decode($json, true);
}

// ===================== ACCOUNTS =====================

function load_accounts()
{
    global $accounts_file;
    if (!file_exists($accounts_file)) return [];
    $content = file_get_contents($accounts_file);
    if (empty($content)) return [];
    $accounts = decrypt_data($content);
    return is_array($accounts) ? $accounts : [];
}

function save_accounts($accounts)
{
    global $accounts_file;
    file_put_contents($accounts_file, encrypt_data($accounts));
}

function add_account_interactive()
{
    clear_screen();
    echo color("=== Новый аккаунт ===", '1;36') . "\n\n";

    $name = prompt_input("  Название (напр. Jummy прод): ");
    if (empty($name)) return null;

    $lk_login = prompt_input("  Email ЛК ATOL: ");
    if (empty($lk_login)) return null;

    $lk_password = prompt_password("  Пароль ЛК ATOL: ");
    if (empty($lk_password)) return null;

    $api_login = prompt_input("  Логин кассового API: ");
    if (empty($api_login)) return null;

    $api_password = prompt_password("  Пароль кассового API: ");
    if (empty($api_password)) return null;

    $group = prompt_input("  Код группы ККТ: ");
    if (empty($group)) return null;

    $env_items = [
        color('Прод', '31') . ' (online.atol.ru)',
        color('Тест', '33') . ' (testonline.atol.ru)',
    ];
    $env_choice = menu_select('Среда', $env_items);
    if ($env_choice === -1) return null;

    // Проверяем авторизацию ЛК
    clear_screen();
    echo color("=== Проверка аккаунта ===", '1;36') . "\n\n";
    echo "  Авторизация в ЛК ATOL... ";

    $cookies = lk_auth($lk_login, $lk_password);
    if (!$cookies) {
        echo color("ОШИБКА", '1;31') . "\n";
        echo "  Не удалось авторизоваться. Проверьте email и пароль.\n";
        wait_any_key();
        return null;
    }
    echo color("OK", '32') . "\n";

    // Проверяем кассовый API
    $test_url = $env_choice === 1
        ? 'https://testonline.atol.ru/possystem/v5'
        : 'https://online.atol.ru/possystem/v5';
    echo "  Авторизация в кассовом API... ";
    $result = atol_request("{$test_url}/getToken", ['login' => $api_login, 'pass' => $api_password]);
    if (!$result || !empty($result['error']['code'])) {
        echo color("ОШИБКА", '1;31') . "\n";
        echo "  " . ($result['error']['text'] ?? 'нет ответа') . "\n";
        wait_any_key();
        return null;
    }
    echo color("OK", '32') . "\n";

    echo "\n  " . color("Аккаунт добавлен!", '1;32') . "\n";
    wait_any_key();

    return [
        'name'        => $name,
        'lk_login'    => $lk_login,
        'lk_password' => $lk_password,
        'login'       => $api_login,
        'password'    => $api_password,
        'group_code'  => $group,
        'is_test'     => $env_choice === 1,
    ];
}

function select_account_screen()
{
    $accounts = load_accounts();

    while (true) {
        $items = [];
        foreach ($accounts as $acc) {
            $env = $acc['is_test'] ? color('[ТЕСТ]', '33') : color('[ПРОД]', '31');
            $items[] = "{$acc['name']} — {$acc['lk_login']} {$env}";
        }
        $items[] = color('+ Добавить аккаунт', '32');
        if (!empty($accounts)) {
            $items[] = color('Удалить аккаунт', '90');
        }
        $items[] = color('Выход', '90');

        $choice = menu_select('ATOL CLI — Выбор аккаунта', $items);

        $add_idx = count($accounts);
        $del_idx = count($accounts) + 1;
        $exit_idx = empty($accounts) ? count($accounts) + 1 : count($accounts) + 2;

        if ($choice === -1 || $choice === $exit_idx) {
            return null;
        }

        if ($choice === $add_idx) {
            $new_acc = add_account_interactive();
            if ($new_acc) {
                $accounts[] = $new_acc;
                save_accounts($accounts);
            }
            continue;
        }

        if (!empty($accounts) && $choice === $del_idx) {
            // Удаление аккаунта
            $del_items = [];
            foreach ($accounts as $acc) {
                $del_items[] = "{$acc['name']} — {$acc['lk_login']}";
            }
            $del_items[] = color("← Назад", '90');

            $del_choice = menu_select('Удалить аккаунт', $del_items);
            if ($del_choice >= 0 && $del_choice < count($accounts)) {
                $confirm_items = [
                    color('Да', '1;31') . ' — удалить',
                    color('Нет', '1;32') . ' — отменить',
                ];
                $confirm = menu_select(
                    'Подтверждение',
                    $confirm_items,
                    "  Удалить аккаунт: {$accounts[$del_choice]['name']}?",
                    1
                );
                if ($confirm === 0) {
                    array_splice($accounts, $del_choice, 1);
                    save_accounts($accounts);
                }
            }
            continue;
        }

        // Выбран существующий аккаунт
        if ($choice >= 0 && $choice < count($accounts)) {
            return $accounts[$choice];
        }
    }
}

// ===================== HTTP =====================

function http_request($url, $data = null, $method = 'POST', $extra_headers = '')
{
    $headers = $extra_headers;
    if ($method === 'POST' && $data !== null) {
        // Добавляем Content-Type только если его нет в extra_headers
        if (stripos($extra_headers, 'content-type:') === false) {
            $headers = "Content-Type: application/json; charset=utf-8\r\n" . $headers;
        }
    }
    $opts = [
        'http' => [
            'method'  => $method,
            'header'  => $headers,
            'timeout' => 30,
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ];
    if ($method === 'POST' && $data !== null) {
        $opts['http']['content'] = is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE);
    }
    $context = stream_context_create($opts);
    $response = @file_get_contents($url, false, $context);
    return ['body' => $response, 'headers' => $http_response_header ?? []];
}

function atol_request($url, $data = null, $method = 'POST', $token = null)
{
    $extra = "Content-Type: application/json; charset=utf-8\r\n";
    if ($token) $extra .= "Token: {$token}\r\n";
    $result = http_request($url, $data, $method, $extra);
    if ($result['body'] === false) return null;
    return json_decode($result['body'], true);
}

function atol_auth()
{
    global $api_url, $login, $password, $token;
    if ($token) return $token;

    $result = atol_request("{$api_url}/getToken", ['login' => $login, 'pass' => $password]);
    if (!$result || !empty($result['error']['code'])) {
        echo "  Ошибка авторизации API: " . ($result['error']['text'] ?? 'нет ответа') . "\n";
        return null;
    }
    $token = $result['token'];
    return $token;
}

// ===================== LK API =====================

function lk_auth($email, $pass)
{
    $login_url = 'https://online.atol.ru/lk/Account/Login';
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:147.0) Gecko/20100101 Firefox/147.0';

    // Шаг 1: GET страницы логина — получить CSRF-токен
    $get_headers = "User-Agent: {$ua}\r\n"
        . "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\n";
    $get_result = http_request($login_url, null, 'GET', $get_headers);
    if ($get_result['body'] === false) return null;

    // Извлечь CSRF-куку
    $csrf_cookie = '';
    $get_cookies = [];
    foreach ($get_result['headers'] as $h) {
        if (stripos($h, 'set-cookie:') === 0) {
            $name_value = explode(';', trim(substr($h, 11)))[0];
            $get_cookies[] = $name_value;
            if (strpos($name_value, '__RequestVerificationToken') === 0) {
                $csrf_cookie = $name_value;
            }
        }
    }

    // Извлечь CSRF-токен из HTML
    $csrf_token = '';
    $html = $get_result['body'];
    if (preg_match('/name=["\']__RequestVerificationToken["\'][^>]*value=["\']([^"\']+)["\']/', $html, $m)) {
        $csrf_token = $m[1];
    } elseif (preg_match('/value=["\']([^"\']+)["\'][^>]*name=["\']__RequestVerificationToken["\']/', $html, $m)) {
        $csrf_token = $m[1];
    } elseif (preg_match('/RequestVerificationToken[^"]*"?\s*[:=]\s*"?([A-Za-z0-9_\-+\/=]{20,})"?/', $html, $m)) {
        $csrf_token = $m[1];
    }

    // Шаг 2: POST логина с CSRF-защитой
    $post_headers = "User-Agent: {$ua}\r\n"
        . "Accept: application/json, text/javascript, */*; q=0.01\r\n"
        . "X-Requested-With: XMLHttpRequest\r\n"
        . "Origin: https://online.atol.ru\r\n"
        . "Referer: https://online.atol.ru/lk/Account/Login\r\n";

    if ($csrf_token) {
        $post_headers .= "RequestVerificationToken: {$csrf_token}\r\n";
    }
    if ($get_cookies) {
        $post_headers .= "Cookie: " . implode('; ', $get_cookies) . "\r\n";
    }

    $result = http_request($login_url, ['Login' => $email, 'Password' => $pass], 'POST', $post_headers);

    if ($result['body'] === false) return null;

    $data = json_decode($result['body'], true);
    if (!$data || ($data['Status'] ?? -1) !== 0 || ($data['Result']['Code'] ?? -1) !== 0) {
        return null;
    }

    // Собрать все куки (CSRF + auth)
    $cookies = $get_cookies;
    foreach ($result['headers'] as $h) {
        if (stripos($h, 'set-cookie:') === 0) {
            $name_value = explode(';', trim(substr($h, 11)))[0];
            $cookies[] = $name_value;
        }
    }

    return implode('; ', $cookies);
}

function lk_fetch_journal($cookies, $days = 30, $limit = 200)
{
    global $lk_date_start, $lk_date_end;

    $tz = new DateTimeZone('Europe/Moscow');
    $end = new DateTime('now', $tz);
    $start = clone $end;
    $start->modify("-{$days} days");

    $lk_date_start = $start->format('Y-m-d\TH:i:sP');
    $lk_date_end   = $end->format('Y-m-d\TH:i:sP');

    $body = [
        'incomingDateTimeStart' => $lk_date_start,
        'incomingDateTimeEnd'   => $lk_date_end,
    ];

    $url = "https://online.atol.ru/api/lk/checkJournal?limit={$limit}";
    $extra = "Content-Type: application/json; charset=utf-8\r\n"
        . "Cookie: {$cookies}\r\n";
    $result = http_request($url, $body, 'POST', $extra);

    if ($result['body'] === false) return null;

    $data = json_decode($result['body'], true);
    if (!$data || ($data['status'] ?? 0) !== 200) return null;

    return $data['response']['data']['data'] ?? [];
}

function lk_fetch_detail($cookies, $uuid)
{
    global $lk_date_start, $lk_date_end;

    $params = http_build_query([
        'incomingDateTimeStart' => $lk_date_start,
        'incomingDateTimeEnd'   => $lk_date_end,
    ]);
    $url = "https://online.atol.ru/api/lk/checkJournal/{$uuid}?{$params}";
    $extra = "Cookie: {$cookies}\r\n";
    $result = http_request($url, null, 'GET', $extra);

    if ($result['body'] === false) return null;

    $data = json_decode($result['body'], true);
    if (!$data || ($data['status'] ?? 0) !== 200) return null;

    return $data['response']['data'] ?? null;
}

function pascal_to_snake($str)
{
    return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $str));
}

function map_enum($value)
{
    return pascal_to_snake($value);
}

/**
 * Маппинг payment_object из PascalCase ЛК в integer для possystem v5.
 */
function map_payment_object($value)
{
    static $map = [
        'Commodity'            => 1,
        'Excise'               => 2,
        'Job'                  => 3,
        'Service'              => 4,
        'GamblingBet'          => 5,
        'GamblingPrize'        => 6,
        'Lottery'              => 7,
        'LotteryPrize'         => 8,
        'IntellectualActivity' => 9,
        'Payment'              => 10,
        'AgentCommission'      => 11,
        'Composite'            => 12,
        'Another'              => 13,
        'PropertyRight'        => 14,
        'NonOperatingIncome'   => 15,
        'InsurancePremium'     => 16,
        'SalesTax'             => 17,
        'ResortFee'            => 18,
        'Deposit'              => 19,
        'Expenditure'          => 20,
        'PensionInsuranceIp'   => 21,
        'PensionInsurance'     => 22,
        'MedicalInsuranceIp'   => 23,
        'MedicalInsurance'     => 24,
        'SocialInsurance'      => 25,
        'CasinoPayment'        => 26,
    ];
    return $map[$value] ?? 1;
}

/**
 * Маппинг measure из текста ЛК в integer для possystem v5 (ФФД 1.2).
 */
function map_measure($value)
{
    static $map = [
        'Штука/единица' => 0,  'шт' => 0,
        'Грамм'         => 10, 'Килограмм'     => 11, 'Тонна'         => 12,
        'Сантиметр'     => 20, 'Дециметр'      => 21, 'Метр'          => 22,
        'Кв. сантиметр' => 30, 'Кв. дециметр'  => 31, 'Кв. метр'      => 32,
        'Миллилитр'     => 40, 'Литр'          => 41, 'Куб. метр'     => 42,
        'Киловатт час'  => 50, 'Гигакалория'   => 51,
        'Сутки'         => 70, 'Час'           => 71, 'Минута'        => 72, 'Секунда' => 73,
        'Килобайт'      => 80, 'Мегабайт'      => 81, 'Гигабайт'     => 82, 'Терабайт' => 83,
        'Другое'        => 255,
    ];
    return $map[$value] ?? 0;
}

/**
 * Конвертирует детали чека из формата ЛК в json_req формат possystem API v5.
 */
function lk_detail_to_json_req($detail, $external_id = '')
{
    $items = [];
    foreach ($detail['receiptItems'] ?? [] as $lk_item) {
        $item = [
            'name'           => $lk_item['name'],
            'price'          => $lk_item['price'],
            'quantity'       => $lk_item['quantity'],
            'sum'            => $lk_item['total'],
            'measure'        => map_measure($lk_item['measure'] ?? 'шт'),
            'payment_method' => map_enum($lk_item['paymentMethod'] ?? 'FullPayment'),
            'payment_object' => map_payment_object($lk_item['paymentObject'] ?? 'Commodity'),
            'vat'            => ['type' => map_enum($lk_item['vatType'] ?? 'None')],
        ];

        // agent_info + supplier_info — только если есть полные данные
        // ЛК не возвращает inn/name поставщика, поэтому пропускаем agent_info
        // чтобы не получить ошибку валидации

        $items[] = $item;
    }

    $payments = [];
    foreach ($detail['payments'] ?? [] as $p) {
        $payments[] = ['type' => $p['type'], 'sum' => $p['sum']];
    }

    $receipt = [
        'client'   => [],
        'items'    => $items,
        'payments' => $payments,
        'total'    => $detail['sum'],
    ];

    if (!empty($detail['buyerEmail']))    $receipt['client']['email'] = $detail['buyerEmail'];
    if (!empty($detail['buyerPhone']))    $receipt['client']['phone'] = $detail['buyerPhone'];
    if (!empty($detail['companyEmail']))  $receipt['company']['email'] = $detail['companyEmail'];
    if (!empty($detail['companyInn']))    $receipt['company']['inn'] = $detail['companyInn'];
    if (!empty($detail['defaultSno']))    $receipt['company']['sno'] = map_enum($detail['defaultSno']);
    if (!empty($detail['paymentAddress'])) $receipt['company']['payment_address'] = $detail['paymentAddress'];

    $vats = [];
    foreach ($detail['vats'] ?? [] as $v) {
        $vats[] = ['type' => map_enum($v['type']), 'sum' => $v['sum']];
    }
    if ($vats) $receipt['vats'] = $vats;

    return [
        'external_id'   => $external_id,
        'timestamp'     => date('d.m.Y H:i:s'),
        'receipt'       => $receipt,
        'document_type' => $detail['receiptType'] ?? 'Sell',
    ];
}

function ensure_json_req(&$receipt)
{
    global $lk_cookies;

    if (!empty($receipt['json_req'])) return true;
    if (!$lk_cookies || empty($receipt['uuid'])) return false;

    $detail = lk_fetch_detail($lk_cookies, $receipt['uuid']);
    if (!$detail) return false;

    $receipt['json_req'] = lk_detail_to_json_req($detail, $receipt['external_id']);
    $receipt['lk_detail'] = $detail;
    return true;
}

function load_receipts_from_api($journal, $state)
{
    $receipts = [];
    foreach ($journal as $item) {
        $receipts[] = [
            'doc_type'      => $item['receiptType'],
            'external_id'   => $item['externalId'] ?? '',
            'uuid'          => $item['uuid'],
            'sum'           => (string)$item['summ'],
            'status'        => strtolower($item['receiptStatus']),
            'error'         => null,
            'email'         => $item['email'] ?? '',
            'phone'         => $item['phone'] ?? '',
            'timestamp'     => $item['registrationDateTime'] ?? '',
            'json_req'      => null,
            'fpd'           => $item['fpd'] ?? null,
            'fn_sn'         => $item['fnSN'] ?? null,
            'receipt_num'   => $item['receiptNumber'] ?? null,
            'shop_name'     => $item['shopName'] ?? null,
            'has_refund'    => false,
            'refund_source' => null,
            'lk_detail'     => null,
        ];
    }

    mark_refunds($receipts, $state);
    return $receipts;
}

// ===================== STATE =====================

function get_order_prefix($external_id)
{
    if (preg_match('/^refund_((?:order|test)_\d+)_/', $external_id, $m)) {
        return $m[1];
    }
    if (preg_match('/^((?:order|test)_\d+)_/', $external_id, $m)) {
        return $m[1];
    }
    return null;
}

function load_state($state_file)
{
    if (!file_exists($state_file)) {
        return ['refunds' => []];
    }
    $data = json_decode(file_get_contents($state_file), true);
    if (!is_array($data) || !isset($data['refunds'])) {
        return ['refunds' => []];
    }
    return $data;
}

function save_state($state_file, $state)
{
    file_put_contents(
        $state_file,
        json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n"
    );
}

function mark_refunds(&$receipts, $state)
{
    $refunded = [];

    foreach ($receipts as $r) {
        if ($r['doc_type'] === 'SellRefund' && $r['status'] === 'done') {
            $prefix = get_order_prefix($r['external_id']);
            if ($prefix) $refunded[$prefix] = 'data';
        }
    }

    foreach ($state['refunds'] as $prefix => $info) {
        if (!isset($refunded[$prefix])) {
            $refunded[$prefix] = 'cli';
        }
    }

    foreach ($receipts as &$r) {
        if ($r['doc_type'] === 'Sell') {
            $prefix = get_order_prefix($r['external_id']);
            if ($prefix && isset($refunded[$prefix])) {
                $r['has_refund'] = true;
                $r['refund_source'] = $refunded[$prefix];
            }
        }
    }
    unset($r);
}

// ===================== FORMATTING =====================

function filter_receipts($receipts, $filter)
{
    $filtered = [];
    foreach ($receipts as $i => $r) {
        if ($filter === 'sell' && $r['doc_type'] !== 'Sell') continue;
        if ($filter === 'refund' && $r['doc_type'] !== 'SellRefund') continue;
        if ($filter === 'need_refund' && ($r['doc_type'] !== 'Sell' || $r['has_refund'])) continue;
        $filtered[] = ['index' => $i, 'receipt' => $r];
    }
    return $filtered;
}

function format_receipt_line($r)
{
    $type_str = $r['doc_type'];
    if ($r['doc_type'] === 'Sell') {
        $type_str = color('Продажа', '32');
    } elseif ($r['doc_type'] === 'SellRefund') {
        $type_str = color('Возврат', '33');
    }

    $status_str = $r['status'];
    if ($r['status'] === 'done') {
        $status_str = color('done', '32');
    } elseif ($r['status'] === 'fail') {
        $status_str = color('fail', '31');
    } elseif ($r['status'] === 'wait') {
        $status_str = color('wait', '33');
    }

    $refund_str = '';
    if ($r['doc_type'] === 'Sell' && $r['has_refund']) {
        $refund_str = ' ' . color("[возврат]", '90');
    } elseif ($r['doc_type'] === 'Sell' && !$r['has_refund']) {
        $refund_str = ' ' . color('[нет возврата]', '31');
    }

    return "{$type_str} | {$status_str} | {$r['sum']} руб. | {$r['external_id']}{$refund_str}";
}

function format_receipt_detail($r, $state = [])
{
    $lines = [];
    $lines[] = "  Тип:       {$r['doc_type']}";
    $lines[] = "  Статус:    {$r['status']}";
    $lines[] = "  UUID:      {$r['uuid']}";
    $lines[] = "  Сумма:     {$r['sum']} руб.";
    $lines[] = "  Дата:      {$r['timestamp']}";
    $lines[] = "  Email:     {$r['email']}";
    $lines[] = "  Телефон:   {$r['phone']}";

    if ($r['doc_type'] === 'Sell') {
        if ($r['has_refund']) {
            $src_label = $r['refund_source'] === 'cli'
                ? 'отправлен через CLI'
                : 'найден в данных';
            $lines[] = "  Возврат:   " . color($src_label, '32');

            $prefix = get_order_prefix($r['external_id']);
            if ($prefix && isset($state['refunds'][$prefix])) {
                $ref = $state['refunds'][$prefix];
                $lines[] = "    UUID:    {$ref['uuid']}";
                $lines[] = "    Статус:  {$ref['status']}";
                $lines[] = "    Дата:    {$ref['sent_at']}";
            }
        } else {
            $lines[] = "  Возврат:   " . color('нет возврата', '31');
        }
    }

    if (!empty($r['error'])) {
        $lines[] = "  Ошибка:    " . color($r['error'], '31');
    }

    // Фискальные данные
    if (!empty($r['fpd'])) {
        $lines[] = "";
        $lines[] = "  " . color("Фискальные данные:", '1');
        $lines[] = "    ФПД:   {$r['fpd']}";
        if (!empty($r['fn_sn']))       $lines[] = "    ФН:    {$r['fn_sn']}";
        if (!empty($r['receipt_num'])) $lines[] = "    №:     {$r['receipt_num']}";
    }

    // Позиции из json_req (конвертированные из ЛК)
    $items = $r['json_req']['receipt']['items'] ?? [];
    if ($items) {
        $lines[] = "";
        $lines[] = "  " . color("Позиции:", '1');
        foreach ($items as $j => $item) {
            $lines[] = sprintf("    %d. %s — %s x %s = %s руб.",
                $j + 1,
                $item['name'] ?? '?',
                $item['price'] ?? '?',
                $item['quantity'] ?? '?',
                $item['sum'] ?? '?'
            );
        }
    }

    // Позиции из lk_detail (если json_req ещё не конвертирован)
    if (!$items && !empty($r['lk_detail']['receiptItems'])) {
        $lines[] = "";
        $lines[] = "  " . color("Позиции:", '1');
        foreach ($r['lk_detail']['receiptItems'] as $j => $item) {
            $lines[] = sprintf("    %d. %s — %s x %s = %s руб.",
                $j + 1,
                $item['name'] ?? '?',
                $item['price'] ?? '?',
                $item['quantity'] ?? '?',
                $item['total'] ?? '?'
            );
        }
    }

    // Фискальные данные из lk_detail
    $proc = $r['lk_detail']['processingResult'] ?? null;
    if ($proc && empty($r['fpd'])) {
        $lines[] = "";
        $lines[] = "  " . color("Фискальные данные:", '1');
        if (!empty($proc['fpd']))              $lines[] = "    ФПД:   {$proc['fpd']}";
        if (!empty($proc['fnNumber']))         $lines[] = "    ФН:    {$proc['fnNumber']}";
        if (!empty($proc['fnDocumentNumber'])) $lines[] = "    ФД:    #{$proc['fnDocumentNumber']}";
        if (!empty($proc['receiptDateTime']))  $lines[] = "    Дата:  {$proc['receiptDateTime']}";
    }

    return implode("\n", $lines);
}

// ===================== ACTIONS =====================

function do_refund(&$r)
{
    global $api_url, $group_code, $token;

    if (empty($r['json_req'])) {
        echo "  Загрузка данных чека из ЛК... ";
        if (!ensure_json_req($r)) {
            echo color("ОШИБКА", '1;31') . "\n";
            echo "  Не удалось получить данные чека.\n";
            return false;
        }
        echo color("OK", '32') . "\n";
    }

    echo "  Отправляю sell_refund для {$r['external_id']}...\n\n";

    $t = atol_auth();
    if (!$t) return false;

    $orig = $r['json_req'];
    $refund_ext_id = 'refund_' . $r['external_id'] . '_' . time();
    $refund_body = [
        'timestamp'   => date('d.m.Y H:i:s'),
        'external_id' => $refund_ext_id,
        'receipt'     => $orig['receipt'],
    ];
    if (!empty($orig['service'])) {
        $refund_body['service'] = $orig['service'];
    }

    $url = "{$api_url}/{$group_code}/sell_refund/?token={$token}";
    $result = atol_request($url, $refund_body, 'POST', $token);

    if ($result && !empty($result['uuid'])) {
        echo "  " . color("OK", '1;32') . " UUID: {$result['uuid']}\n";
        echo "  Статус: {$result['status']}\n";
        return [
            'uuid'   => $result['uuid'],
            'status' => $result['status'],
            'ext_id' => $refund_ext_id,
        ];
    } elseif ($result && !empty($result['error'])) {
        echo "  " . color("ОШИБКА", '1;31') . ": {$result['error']['text']}\n";
    } else {
        echo "  " . color("ОШИБКА", '1;31') . ": нет ответа от ATOL\n";
    }
    return false;
}

function do_check_status($uuid)
{
    global $api_url, $group_code, $token;

    echo "  Проверяю статус UUID: {$uuid}...\n\n";

    $t = atol_auth();
    if (!$t) return;

    $url = "{$api_url}/{$group_code}/report/{$uuid}?token={$token}";
    $result = atol_request($url, null, 'GET', $token);

    if (!$result) {
        echo "  " . color("ОШИБКА", '1;31') . ": нет ответа\n";
        return;
    }

    $status = $result['status'] ?? '?';
    if ($status === 'done') {
        echo "  Статус: " . color('done', '32') . "\n";
    } elseif ($status === 'fail') {
        echo "  Статус: " . color('fail', '31') . "\n";
        if (!empty($result['error'])) {
            echo "  Ошибка: {$result['error']['text']}\n";
        }
    } elseif ($status === 'wait') {
        echo "  Статус: " . color('wait (в обработке)', '33') . "\n";
    } else {
        echo "  Статус: {$status}\n";
    }

    $payload = $result['payload'] ?? null;
    if ($payload) {
        echo "  ФД:   #{$payload['fiscal_document_number']}\n";
        echo "  ФПД:  {$payload['fiscal_document_attribute']}\n";
        if (!empty($payload['ofd_receipt_url'])) {
            echo "  Чек:  {$payload['ofd_receipt_url']}\n";
        }
    }
}

// ===================== MAIN =====================

// Выбор аккаунта
$account = select_account_screen();
if (!$account) {
    clear_screen();
    echo "Выход.\n";
    exit(0);
}

// Настройка из выбранного аккаунта
$login      = $account['login'];
$password   = $account['password'];
$group_code = $account['group_code'];
$is_test    = $account['is_test'] ?? false;
$api_url    = $is_test
    ? 'https://testonline.atol.ru/possystem/v5'
    : 'https://online.atol.ru/possystem/v5';

// Авторизация и загрузка
clear_screen();
$env_str = $is_test ? color('ТЕСТ', '33') : color('ПРОД', '31');
echo color("=== {$account['name']} ===", '1;36') . " {$env_str}\n\n";

echo "  Авторизация в ЛК ATOL... ";
$lk_cookies = lk_auth($account['lk_login'], $account['lk_password']);
if (!$lk_cookies) {
    fwrite(STDERR, color("ОШИБКА", '1;31') . "\n");
    fwrite(STDERR, "  Не удалось авторизоваться. Попробуйте обновить пароль.\n");
    exit(1);
}
echo color("OK", '32') . "\n";

echo "  Загрузка журнала чеков (за {$days} дн.)... ";
$journal = lk_fetch_journal($lk_cookies, $days);
if ($journal === null) {
    fwrite(STDERR, color("ОШИБКА", '1;31') . "\n");
    fwrite(STDERR, "  Ошибка загрузки журнала.\n");
    exit(1);
}
echo color(count($journal) . " чеков", '32') . "\n";

$state = load_state($state_file);
$receipts = load_receipts_from_api($journal, $state);

sleep(1);

// Главное меню
$filter_names = [
    'all'         => 'Все',
    'sell'        => 'Продажи',
    'refund'      => 'Возвраты',
    'need_refund' => 'Без возврата',
];

$main_filters = ['all', 'sell', 'refund', 'need_refund'];
$main_pos = 0;

while (true) {
    $sells_count = 0;
    $refunded_count = 0;
    $need_refund_count = 0;
    foreach ($receipts as $r) {
        if ($r['doc_type'] === 'Sell') {
            $sells_count++;
            if ($r['has_refund']) $refunded_count++;
            else $need_refund_count++;
        }
    }

    $app_title = "{$account['name']} | {$env_str} | Период: {$days} дн. | Продаж: {$sells_count}, возвратов: {$refunded_count}, без возврата: {$need_refund_count}";

    $main_items = [
        "Все чеки (" . count($receipts) . ")",
        "Только продажи ({$sells_count})",
        'Только возвраты',
        "Продажи без возврата ({$need_refund_count})",
        'Проверить статус по UUID',
        "Период: {$days} дн. " . color('(изменить)', '36'),
        color('Сменить аккаунт', '36'),
        color('Выход', '90'),
    ];

    $choice = menu_select($app_title, $main_items, '', $main_pos);

    if ($choice === -1 || $choice === 7) {
        clear_screen();
        echo "Выход.\n";
        break;
    }

    if ($choice === 5) {
        // Изменение периода
        $period_items = [
            '7 дней',
            '14 дней',
            '30 дней',
            '60 дней',
            '90 дней',
            color('Ввести вручную', '36'),
        ];
        $period_values = [7, 14, 30, 60, 90];
        // Найти текущий период в списке
        $cur_sel = array_search($days, $period_values);
        if ($cur_sel === false) $cur_sel = 2;

        $p_choice = menu_select('Период загрузки чеков', $period_items, '', $cur_sel);
        if ($p_choice >= 0 && $p_choice < count($period_values)) {
            $days = $period_values[$p_choice];
        } elseif ($p_choice === count($period_values)) {
            $input = prompt_input("\n  Количество дней: ");
            $input = (int)$input;
            if ($input > 0 && $input <= 365) {
                $days = $input;
            } else {
                echo "  Некорректное значение (1-365)\n";
                wait_any_key();
                continue;
            }
        } else {
            continue;
        }

        // Перезагрузка журнала
        clear_screen();
        echo color("=== Загрузка за {$days} дн. ===", '1;36') . "\n\n";
        echo "  Загрузка журнала чеков... ";
        $token = null;
        $journal = lk_fetch_journal($lk_cookies, $days);
        if ($journal === null) {
            echo color("ОШИБКА", '1;31') . "\n";
            wait_any_key();
            continue;
        }
        echo color(count($journal) . " чеков", '32') . "\n";
        $receipts = load_receipts_from_api($journal, $state);
        $main_pos = 0;
        sleep(1);
        continue;
    }

    if ($choice === 6) {
        // Перезапуск выбора аккаунта
        $token = null;
        $lk_cookies = null;

        $account = select_account_screen();
        if (!$account) {
            clear_screen();
            echo "Выход.\n";
            break;
        }

        $login      = $account['login'];
        $password   = $account['password'];
        $group_code = $account['group_code'];
        $is_test    = $account['is_test'] ?? false;
        $api_url    = $is_test
            ? 'https://testonline.atol.ru/possystem/v5'
            : 'https://online.atol.ru/possystem/v5';
        $env_str    = $is_test ? color('ТЕСТ', '33') : color('ПРОД', '31');

        clear_screen();
        echo color("=== {$account['name']} ===", '1;36') . " {$env_str}\n\n";

        echo "  Авторизация в ЛК ATOL... ";
        $lk_cookies = lk_auth($account['lk_login'], $account['lk_password']);
        if (!$lk_cookies) {
            echo color("ОШИБКА", '1;31') . "\n";
            wait_any_key();
            continue;
        }
        echo color("OK", '32') . "\n";

        echo "  Загрузка журнала чеков (за {$days} дн.)... ";
        $journal = lk_fetch_journal($lk_cookies, $days);
        if ($journal === null) {
            echo color("ОШИБКА", '1;31') . "\n";
            wait_any_key();
            continue;
        }
        echo color(count($journal) . " чеков", '32') . "\n";

        $state = load_state($state_file);
        $receipts = load_receipts_from_api($journal, $state);
        $main_pos = 0;

        sleep(1);
        continue;
    }

    $main_pos = $choice;

    if ($choice === 4) {
        $uuid = prompt_input("\n  UUID: ");
        if ($uuid) {
            clear_screen();
            echo color("=== Статус чека ===", '1;36') . "\n\n";
            do_check_status($uuid);
            wait_any_key();
        }
        continue;
    }

    $filter = $main_filters[$choice];
    $rcpt_pos = 0;

    while (true) {
        $filtered = filter_receipts($receipts, $filter);

        if (empty($filtered)) {
            clear_screen();
            echo color("=== Чеки: {$filter_names[$filter]} ===", '1;36') . "\n\n";
            echo "  Нет чеков по фильтру.\n";
            wait_any_key();
            break;
        }

        $rcpt_items = [];
        foreach ($filtered as $item) {
            $rcpt_items[] = format_receipt_line($item['receipt']);
        }
        $rcpt_items[] = color("← Назад", '90');

        $rcpt_title = "Чеки: {$filter_names[$filter]} (" . count($filtered) . ")";
        $rcpt_choice = menu_select($rcpt_title, $rcpt_items, '', $rcpt_pos);

        if ($rcpt_choice === -1 || $rcpt_choice === count($rcpt_items) - 1) {
            break;
        }

        $rcpt_pos = $rcpt_choice;
        $orig_idx = $filtered[$rcpt_choice]['index'];

        while (true) {
            // Подгружаем детали из ЛК API
            if (empty($receipts[$orig_idx]['json_req']) && $lk_cookies) {
                ensure_json_req($receipts[$orig_idx]);
            }
            $receipt = $receipts[$orig_idx];
            $detail = format_receipt_detail($receipt, $state);

            $act_items = [];
            $act_keys = [];

            if ($receipt['doc_type'] === 'Sell' && $receipt['status'] === 'done' && !$receipt['has_refund']) {
                $act_items[] = color('Отправить возврат', '33') . ' (sell_refund)';
                $act_keys[] = 'refund';
            }
            // Обновить статус возврата (если возврат отправлен через CLI)
            $refund_prefix = get_order_prefix($receipt['external_id']);
            if ($receipt['has_refund'] && $refund_prefix && isset($state['refunds'][$refund_prefix])) {
                $ref_status = $state['refunds'][$refund_prefix]['status'] ?? '';
                $label = $ref_status === 'done'
                    ? 'Обновить статус возврата (' . color('done', '32') . ')'
                    : 'Обновить статус возврата (' . color($ref_status, '33') . ')';
                $act_items[] = $label;
                $act_keys[] = 'refund_status';
            }
            $act_items[] = 'Проверить статус (report)';
            $act_keys[] = 'status';
            if (!empty($receipt['json_req'])) {
                $act_items[] = 'Показать JSON запроса';
                $act_keys[] = 'json';
            }
            $act_items[] = color("← Назад", '90');
            $act_keys[] = 'back';

            $act_choice = menu_select("Чек: {$receipt['external_id']}", $act_items, $detail);

            if ($act_choice === -1 || $act_keys[$act_choice] === 'back') {
                break;
            }

            $action = $act_keys[$act_choice];

            if ($action === 'refund') {
                $confirm_header = "  Чек:   {$receipt['external_id']}\n"
                    . "  Сумма: {$receipt['sum']} руб.";
                $confirm_items = [
                    color('Да', '1;32') . ' — отправить возврат',
                    color('Нет', '1;31') . ' — отменить',
                ];
                $confirm = menu_select('Подтверждение возврата', $confirm_items, $confirm_header, 1);

                if ($confirm === 0) {
                    clear_screen();
                    echo color("=== Возврат ===", '1;36') . "\n\n";
                    $refund_result = do_refund($receipts[$orig_idx]);
                    if ($refund_result) {
                        $receipts[$orig_idx]['has_refund'] = true;
                        $receipts[$orig_idx]['refund_source'] = 'cli';

                        $prefix = get_order_prefix($receipt['external_id']);
                        if ($prefix) {
                            $state['refunds'][$prefix] = [
                                'uuid'            => $refund_result['uuid'],
                                'status'          => $refund_result['status'],
                                'ext_id'          => $refund_result['ext_id'],
                                'original_ext_id' => $receipt['external_id'],
                                'sum'             => $receipt['sum'],
                                'sent_at'         => date('Y-m-d H:i:s'),
                            ];
                            save_state($state_file, $state);
                        }

                        echo "\n  " . color("Статус обновлён и сохранён", '1;32') . "\n";
                    }
                    wait_any_key();
                }
            } elseif ($action === 'refund_status') {
                $ref = $state['refunds'][$refund_prefix];
                clear_screen();
                echo color("=== Статус возврата ===", '1;36') . "\n\n";
                echo "  Возврат UUID: {$ref['uuid']}\n";
                echo "  Текущий статус: {$ref['status']}\n\n";

                $t = atol_auth();
                if ($t) {
                    $url = "{$api_url}/{$group_code}/report/{$ref['uuid']}?token={$token}";
                    $result = atol_request($url, null, 'GET', $token);
                    if ($result) {
                        $new_status = $result['status'] ?? '?';
                        if ($new_status === 'done') {
                            echo "  Новый статус: " . color('done', '1;32') . "\n";
                        } elseif ($new_status === 'fail') {
                            echo "  Новый статус: " . color('fail', '1;31') . "\n";
                            if (!empty($result['error'])) {
                                echo "  Ошибка: {$result['error']['text']}\n";
                            }
                        } elseif ($new_status === 'wait') {
                            echo "  Новый статус: " . color('wait (в обработке)', '33') . "\n";
                        } else {
                            echo "  Новый статус: {$new_status}\n";
                        }

                        $payload = $result['payload'] ?? null;
                        if ($payload) {
                            echo "  ФД:   #{$payload['fiscal_document_number']}\n";
                            echo "  ФПД:  {$payload['fiscal_document_attribute']}\n";
                            if (!empty($payload['ofd_receipt_url'])) {
                                echo "  Чек:  {$payload['ofd_receipt_url']}\n";
                            }
                        }

                        // Обновить статус в state
                        if ($new_status !== $ref['status']) {
                            $state['refunds'][$refund_prefix]['status'] = $new_status;
                            save_state($state_file, $state);
                            echo "\n  " . color("Статус сохранён", '1;32') . "\n";
                        }
                    } else {
                        echo "  " . color("ОШИБКА", '1;31') . ": нет ответа\n";
                    }
                }
                wait_any_key();
            } elseif ($action === 'status') {
                clear_screen();
                echo color("=== Статус: {$receipt['external_id']} ===", '1;36') . "\n\n";
                do_check_status($receipt['uuid']);
                wait_any_key();
            } elseif ($action === 'json') {
                clear_screen();
                echo color("=== JSON: {$receipt['external_id']} ===", '1;36') . "\n\n";
                echo json_encode($receipt['json_req'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
                wait_any_key();
            }
        }
    }
}
