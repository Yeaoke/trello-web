<?php
declare(strict_types=1);

namespace App\Http;

use App\BoardService;
use App\Database;
use Illuminate\Database\UniqueConstraintViolationException;

final class BoardApi
{
    public function handle(string $path, string $method): array
    {
        ini_set('session.use_strict_mode', '1');
        session_name('sortix_session');
        session_set_cookie_params([
            'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => getenv('APP_SECURE_COOKIE') === '1' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        ]);
        if (!session_start()) {
            throw new \RuntimeException('Session storage unavailable');
        }
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        $csrf = $_SESSION['csrf'];
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if (!in_array($method, ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            throw new ApiError(405, 'Метод не поддерживается.');
        }
        if ($method === 'POST' && !hash_equals($csrf, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new ApiError(403, 'Сессия устарела. Обновите страницу.');
        }

        if ($method === 'GET' && $path === '/api/session') {
            session_write_close();
            $user = $userId === 0 ? null : Database::connection()->table('users')
                ->where('user_id', $userId)->first(['user_id', 'name', 'email']);
            return ['csrf' => $csrf, 'user' => $user];
        }
        if ($method === 'POST' && in_array($path, ['/api/register', '/api/login', '/api/logout'], true)) {
            return $this->authenticate($path, $this->body());
        }

        session_write_close();
        if ($userId === 0 || !Database::connection()->table('users')->where('user_id', $userId)->exists()) {
            throw new ApiError(401, 'Войдите в аккаунт.');
        }
        $boards = new BoardService(Database::connection(), $userId);
        if ($path === '/api/boards') {
            return $method === 'GET' ? ['boards' => $boards->list()] : $boards->create($this->body());
        }
        if ($method === 'GET' && preg_match('~^/api/boards/([1-9][0-9]{0,8})$~D', $path, $match)) {
            return $boards->detail((int) $match[1]);
        }
        if ($method === 'GET' && preg_match('~^/api/boards/([1-9][0-9]{0,8})/cards/([1-9][0-9]{0,8})/comments$~D', $path, $match)) {
            return ['comments' => $boards->comments((int) $match[1], (int) $match[2])];
        }
        if ($method === 'POST' && preg_match('~^/api/boards/([1-9][0-9]{0,8})/([a-z-]+)$~D', $path, $match)) {
            return $boards->change((int) $match[1], $match[2], $this->body());
        }
        throw new ApiError(404, 'Запрос не найден.');
    }

    private function authenticate(string $path, Input $input): array
    {
        if ($path === '/api/logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            return ['csrf' => $_SESSION['csrf'], 'user' => null];
        }
        $users = Database::connection()->table('users');
        $email = $input->email();
        $password = $input->password($path === '/api/register');
        if ($path === '/api/register') {
            $name = $input->text('name', 80);
            try {
                $id = $users->insertGetId([
                    'email' => $email, 'name' => $name, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ], 'user_id');
            } catch (UniqueConstraintViolationException) {
                throw new ApiError(409, 'Такой email уже зарегистрирован.');
            }
            $user = (object) ['user_id' => $id, 'name' => $name, 'email' => $email];
        } else {
            if (($_SESSION['login_until'] ?? 0) > time()) {
                throw new ApiError(429, 'Слишком много попыток. Попробуйте через минуту.');
            }
            $user = $users->where('email', $email)->first(['user_id', 'name', 'email', 'password_hash']);
            $hash = $user->password_hash ?? '$2y$12$4WFJQ.PAQMrOe7VXflHYN.ETUz8cF8rDsc8kz.7TVzVLVfhV7nu3a';
            if (!password_verify($password, $hash) || $user === null) {
                $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
                if ($_SESSION['login_attempts'] >= 5) {
                    $_SESSION['login_until'] = time() + 60;
                    $_SESSION['login_attempts'] = 0;
                }
                throw new ApiError(401, 'Неверный email или пароль.');
            }
            unset($user->password_hash);
        }
        session_regenerate_id(true);
        $_SESSION = ['user_id' => (int) $user->user_id, 'csrf' => bin2hex(random_bytes(32))];
        return ['csrf' => $_SESSION['csrf'], 'user' => $user];
    }

    private function body(): Input
    {
        $raw = file_get_contents('php://input', false, null, 0, 131073);
        if ($raw === false || strlen($raw) > 131072) {
            throw new ApiError(413, 'Запрос слишком большой.');
        }
        if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            throw new ApiError(415, 'Ожидался JSON.');
        }
        try {
            $data = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiError(400, 'Не удалось прочитать JSON.');
        }
        if (!$data instanceof \stdClass) {
            throw new ApiError(400, 'Ожидался JSON-объект.');
        }
        return new Input((array) $data);
    }
}
