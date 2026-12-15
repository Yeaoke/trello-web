<?php
declare(strict_types=1);

final class Client
{
    private string $cookie = '';
    private string $csrf = '';

    public function call(string $route, ?array $data = null, int $expected = 200, bool $sendToken = true): array
    {
        $headers = ['Accept: application/json'];
        if ($this->cookie !== '') {
            $headers[] = 'Cookie: ' . $this->cookie;
        }
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
            if ($sendToken) {
                $headers[] = 'X-CSRF-Token: ' . $this->csrf;
            }
        }
        $options = [
            'method' => $data === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $data === null ? '' : json_encode((object) $data, JSON_THROW_ON_ERROR),
            'ignore_errors' => true, 'timeout' => 15,
        ];
        $url = rtrim(getenv('SORTIX_TEST_URL') ?: 'http://nginx', '/');
        $stream = fopen($url . '/api/' . $route, 'r', false, stream_context_create(['http' => $options]));
        if ($stream === false) {
            throw new RuntimeException('Cannot connect to Sortix.');
        }
        $metadata = stream_get_meta_data($stream);
        $raw = stream_get_contents($stream);
        fclose($stream);
        $responseHeaders = $metadata['wrapper_data'] ?? [];
        preg_match('/^HTTP\/\S+ (\d{3})/', $responseHeaders[0] ?? '', $matches);
        verify((int) ($matches[1] ?? 0) === $expected, "$route expected HTTP $expected, got " . ($matches[1] ?? '-') . " $raw");
        foreach ($responseHeaders as $header) {
            if (preg_match('/^Set-Cookie:\s*(sortix_session=[^;]+)/i', $header, $matches)) {
                $this->cookie = $matches[1];
            }
        }
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $this->csrf = $decoded['csrf'] ?? $this->csrf;
        return $decoded;
    }
}

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../vendor/autoload.php';
$db = \App\Database::connection();
$tag = bin2hex(random_bytes(6));
$ownerEmail = "owner-$tag@example.test";
$teamEmail = "member-$tag@example.test";
$owner = new Client();
$team = new Client();
$credentials = ['password' => 'Smoke-test-pass-12'];
try {
    $owner->call('boards', null, 401);
    $owner->call('session');
    $owner->call('register', $credentials + ['email' => $ownerEmail, 'name' => 'Owner'], 403, false);
    $owner->call('register', $credentials + ['email' => $ownerEmail, 'name' => 'Owner']);
    $team->call('session');
    $memberId = $team->call('register', $credentials + ['email' => $teamEmail, 'name' => 'Member'])['user']['user_id'];

    $sample = $owner->call('boards', ['title' => 'Example', 'theme' => 'violet', 'example' => true])['id'];
    verify(count($owner->call("boards/$sample")['cards']) > 0, 'Example cards are missing.');
    $owner->call("boards/$sample/board-delete", []);

    $board = $owner->call('boards', ['title' => 'Smoke board', 'theme' => 'violet', 'example' => false])['id'];
    $route = 'boards/' . $board;
    $detail = $owner->call($route);
    verify(count($detail['columns']) === 4, 'Default lists are missing.');
    [$first, $second] = array_column($detail['columns'], 'column_id');
    $team->call($route, null, 404);
    $owner->call($route . '/member-save', ['email' => $teamEmail, 'role' => 'viewer']);
    verify($team->call($route)['board']['role'] === 'viewer', 'Viewer role missing.');
    $team->call($route . '/card-create', ['column_id' => $first, 'title' => 'Denied'], 403);
    $owner->call($route . '/member-save', ['email' => $teamEmail, 'role' => 'editor']);
    $card = $team->call($route . '/card-create', ['column_id' => $first, 'title' => 'First card'])['id'];
    $secondCard = $team->call($route . '/card-create', ['column_id' => $second, 'title' => 'Second card'])['id'];

    $team->call($route . '/card-move', ['card_id' => $card, 'column_id' => $second, 'before_id' => $secondCard]);
    $team->call($route . '/card-update', [
        'card_id' => $card, 'title' => 'Updated', 'content' => 'Details', 'label' => 'design',
        'priority' => 3, 'due_date' => '2030-01-15', 'assignee_user_id' => $memberId, 'is_completed' => true,
    ]);
    $team->call($route . '/check-create', ['card_id' => $card, 'title' => 'Step']);
    $team->call($route . '/comment', ['card_id' => $card, 'body' => 'Works']);
    $cards = $owner->call($route)['cards'];
    verify(array_column($cards, 'card_id') === [$card, $secondCard], 'Card order was not persisted.');
    verify($cards[0]['title'] === 'Updated' && $cards[0]['is_completed'] === true && count($cards[0]['checklist']) === 1,
        'Card fields or checklist did not persist.');
    verify(count($owner->call("$route/cards/$card/comments")['comments']) === 1, 'Comment did not persist.');
    $team->call($route . '/column-delete', ['column_id' => $second], 409);
    $team->call($route . '/card-delete', ['card_id' => $card], 409);
    $team->call($route . '/card-archive', ['card_id' => $card, 'archived' => true]);
    $team->call($route . '/card-archive', ['card_id' => $card, 'archived' => false]);
    $owner->call($route . '/member-remove', ['user_id' => $memberId]);
    $team->call($route, null, 404);
    verify($owner->call($route)['cards'][0]['assignee_user_id'] === null, 'Removed member still assigned.');
    $owner->call('logout', []);
    $owner->call('boards', null, 401);
    $owner->call('login', $credentials + ['email' => $ownerEmail]);
    $owner->call($route . '/board-delete', []);
    $owner->call($route, null, 404);
    echo "Sortix smoke test passed.\n";
} finally {
    $db->table('users')->whereIn('email', [$ownerEmail, $teamEmail])->delete();
}
