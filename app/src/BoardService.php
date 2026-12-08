<?php
declare(strict_types=1);

namespace App;

use App\Http\ApiError;
use App\Http\Input;
use Illuminate\Database\ConnectionInterface;

final class BoardService
{
    private const THEMES = ['violet', 'ocean', 'moss', 'coral'];
    private const LABELS = ['design', 'product', 'engineering', 'research', 'operations'];

    public function __construct(private readonly ConnectionInterface $db, private readonly int $userId)
    {
    }

    public function list(): array
    {
        return $this->db->table('boards as b')
            ->leftJoin('board_members as m', fn ($join) => $join->on('m.board_id', '=', 'b.board_id')
                ->where('m.user_id', $this->userId))
            ->leftJoin('board_stars as s', fn ($join) => $join->on('s.board_id', '=', 'b.board_id')
                ->where('s.user_id', $this->userId))
            ->where(fn ($query) => $query->where('b.owner_user_id', $this->userId)
                ->orWhereNotNull('m.user_id')->orWhere('b.is_public', true))
            ->select('b.*', 'm.role')->selectRaw('s.user_id IS NOT NULL AS starred')
            ->orderByRaw('s.user_id IS NOT NULL DESC')->orderByDesc('b.board_id')->get()->all();
    }

    public function create(Input $input): array
    {
        return $this->db->transaction(function () use ($input): array {
            $title = $input->text('title', 120);
            $boardId = $this->db->table('boards')->insertGetId([
                'title' => $title,
                'description' => $input->text('description', 2000, false),
                'theme' => $input->choice('theme', self::THEMES),
                'owner_user_id' => $this->userId,
            ], 'board_id');
            $board = (object) ['board_id' => $boardId, 'role' => 'owner'];
            $columns = [];
            foreach (['В планах', 'В работе', 'На проверке', 'Готово'] as $name) {
                $columns[] = $this->createColumn($board, $name);
            }
            if ($input->flag('example')) {
                $examples = [
                    [0, 'Собрать обратную связь', 'Поговорить с командой и записать идеи для следующей итерации.', 'research', 1],
                    [0, 'Подготовить структуру справки', 'Собрать частые вопросы и продумать навигацию.', 'product', 0],
                    [1, 'Обновить экран проекта', 'Уточнить состав панели и проверить мобильную версию.', 'design', 3],
                    [1, 'Добавить историю изменений', 'Показать последние события на доске.', 'engineering', 2],
                    [2, 'Проверить сценарий регистрации', 'Создать аккаунт и первую доску с чистого браузера.', 'engineering', 2],
                    [3, 'Согласовать цели спринта', 'Подтверждён список задач для команды.', 'product', 0],
                ];
                foreach ($examples as [$index, $name, $content, $label, $priority]) {
                    $this->createCard($board, $columns[$index], $name, [
                        'content' => $content, 'label' => $label, 'priority' => $priority, 'is_completed' => $index === 3,
                    ]);
                }
            }
            $this->activity($board, 'board_created', $title);
            return ['id' => $boardId];
        });
    }

    public function detail(int $id): array
    {
        return $this->db->transaction(function () use ($id): array {
            $board = $this->access($id, false);
            $board->starred = $this->starQuery($board)->exists();
            $columns = $this->columns($board)->orderBy('ordinal_position')->orderBy('column_id')->get();
            $cards = $this->cards($board)->orderBy('sort_index')->orderBy('card_id')->get();
            $checklists = $this->db->table('card_checklist_items')->whereIn('card_id', $cards->pluck('card_id'))
                ->orderBy('id')->get()->groupBy('card_id');
            foreach ($cards as $card) {
                $card->checklist = $checklists->get($card->card_id)?->all() ?? [];
            }
            $members = $this->db->table('users as u')
                ->leftJoin('board_members as m', fn ($join) => $join->on('m.user_id', '=', 'u.user_id')
                    ->where('m.board_id', $id))
                ->where(fn ($query) => $query->where('u.user_id', $board->owner_user_id)->orWhereNotNull('m.user_id'))
                ->select('u.user_id', 'u.name', 'm.role')->orderBy('u.name')->get();
            foreach ($members as $member) {
                if ((int) $member->user_id === (int) $board->owner_user_id) {
                    $member->role = 'owner';
                }
            }
            $activity = $this->db->table('board_activity as a')->leftJoin('users as u', 'u.user_id', '=', 'a.user_id')
                ->where('a.board_id', $id)->select('a.action', 'a.subject', 'a.created_at', 'u.name')
                ->orderByDesc('a.id')->limit(40)->get();
            return compact('board', 'columns', 'cards', 'members', 'activity');
        });
    }

    public function comments(int $id, int $cardId): array
    {
        return $this->db->transaction(function () use ($id, $cardId): array {
            $card = $this->card($this->access($id, false), $cardId);
            return $this->db->table('card_comments as c')->leftJoin('users as u', 'u.user_id', '=', 'c.user_id')
                ->where('c.card_id', $card->card_id)->select('c.id', 'c.body', 'c.created_at', 'u.name')
                ->orderByDesc('c.id')->limit(100)->get()->all();
        });
    }

    public function change(int $id, string $action, Input $input): array
    {
        return $this->db->transaction(function () use ($id, $action, $input): array {
            $board = $this->access($id, true);
            if ($action === 'star') {
                $star = $this->starQuery($board);
                if ($star->exists()) {
                    $star->delete();
                    return ['starred' => false];
                }
                $this->db->table('board_stars')->insert(['board_id' => $id, 'user_id' => $this->userId]);
                return ['starred' => true];
            }
            if ($board->role === 'viewer') {
                throw new ApiError(403, 'У вас есть доступ только для просмотра.');
            }
            return match ($action) {
                'board-update', 'board-delete', 'member-save', 'member-remove' => $this->manage($board, $action, $input),
                'column-create', 'column-update', 'column-move', 'column-delete' => $this->changeColumn($board, $action, $input),
                'card-create', 'card-update', 'card-move', 'card-archive', 'card-delete',
                'check-create', 'check-toggle', 'check-delete', 'comment' => $this->changeCard($board, $action, $input),
                default => throw new ApiError(404, 'Команда не найдена.'),
            };
        });
    }

    private function access(int $id, bool $write): object
    {
        $query = $this->db->table('boards')->where('board_id', $id);
        $board = ($write ? $query->lockForUpdate() : $query->sharedLock())->first();
        if ($board !== null) {
            $board->role = (int) $board->owner_user_id === $this->userId ? 'owner'
                : $this->db->table('board_members')->where('board_id', $id)
                    ->where('user_id', $this->userId)->value('role');
            $board->role ??= $board->is_public ? 'viewer' : null;
            if ($board->role !== null) {
                return $board;
            }
        }
        throw new ApiError(404, 'Доска не найдена.');
    }

    private function manage(object $board, string $action, Input $input): array
    {
        if ($board->role !== 'owner') {
            throw new ApiError(403, 'Эта команда доступна владельцу доски.');
        }
        $query = $this->db->table('boards')->where('board_id', $board->board_id);
        switch ($action) {
            case 'board-update':
                $title = $input->text('title', 120);
                $query->update([
                    'title' => $title, 'description' => $input->text('description', 2000, false),
                    'theme' => $input->choice('theme', self::THEMES), 'is_public' => $input->flag('is_public'),
                    'updated_datetime' => $this->db->raw('CURRENT_TIMESTAMP'),
                ]);
                $this->activity($board, 'board_updated', $title);
                break;
            case 'board-delete':
                $query->delete();
                break;
            case 'member-save':
                $user = $this->db->table('users')->where('email', $input->email())->first(['user_id', 'name']);
                if ($user === null) {
                    throw new ApiError(404, 'Пользователь с таким email ещё не зарегистрирован.');
                }
                if ((int) $user->user_id === $this->userId) {
                    throw new ApiError(422, 'Владелец уже входит в команду.');
                }
                $this->db->table('board_members')->upsert([[
                    'board_id' => $board->board_id, 'user_id' => $user->user_id,
                    'role' => $input->choice('role', ['editor', 'viewer']),
                ]], ['board_id', 'user_id'], ['role']);
                $this->activity($board, 'member_saved', $user->name);
                break;
            case 'member-remove':
                $member = $input->integer('user_id');
                $removed = $this->db->table('board_members')->where('board_id', $board->board_id)
                    ->where('user_id', $member)->delete();
                if ($removed > 0) {
                    $this->cards($board)->where('assignee_user_id', $member)->update(['assignee_user_id' => null]);
                    $this->activity($board, 'member_removed', $this->db->table('users')->where('user_id', $member)->value('name') ?? '');
                }
                break;
        }
        return [];
    }

    private function changeColumn(object $board, string $action, Input $input): array
    {
        if ($action === 'column-create') {
            $title = $input->text('title', 120);
            $id = $this->createColumn($board, $title);
            $this->activity($board, 'column_created', $title);
            return ['id' => $id];
        }
        $column = $this->column($board, $input->integer('column_id'));
        $query = $this->columns($board)->where('column_id', $column->column_id);
        if ($action === 'column-delete') {
            if ($this->cards($board)->where('column_id', $column->column_id)->exists()) {
                throw new ApiError(409, 'Перенесите активные и архивные карточки из колонки перед удалением.');
            }
            $query->delete();
        } elseif ($action === 'column-update') {
            $column->title = $input->text('title', 120);
            $query->update(['title' => $column->title]);
        } else {
            $ids = $this->columns($board)->orderBy('ordinal_position')->orderBy('column_id')
                ->pluck('column_id')->map(fn ($id) => (int) $id)->all();
            $id = (int) $column->column_id;
            $index = array_search($id, $ids, true);
            $offset = $input->choice('direction', ['left', 'right']) === 'left' ? -1 : 1;
            if (!isset($ids[$index + $offset])) {
                return [];
            }
            [$ids[$index], $ids[$index + $offset]] = [$ids[$index + $offset], $ids[$index]];
            foreach ($ids as $position => $columnId) {
                $this->columns($board)->where('column_id', $columnId)->update(['ordinal_position' => $position]);
            }
        }
        $this->activity($board, str_replace('-', '_', $action), $column->title);
        return [];
    }

    private function changeCard(object $board, string $action, Input $input): array
    {
        if ($action === 'card-create') {
            $columnId = $input->integer('column_id');
            $this->column($board, $columnId);
            $title = $input->text('title', 180);
            $id = $this->createCard($board, $columnId, $title);
            $this->activity($board, 'card_created', $title);
            return ['id' => $id];
        }
        $card = $this->card($board, $input->integer('card_id'));
        $query = $this->cards($board)->where('card_id', $card->card_id);
        $event = str_replace('-', '_', $action);
        switch ($action) {
            case 'card-update':
                $label = $input->text('label', 40, false);
                if ($label !== '' && !in_array($label, self::LABELS, true)) {
                    throw new ApiError(422, 'Выберите метку из списка.');
                }
                $assignee = $input->optionalId('assignee_user_id');
                if ($assignee !== null && $assignee !== (int) $board->owner_user_id
                    && !$this->db->table('board_members')->where('board_id', $board->board_id)
                        ->where('user_id', $assignee)->exists()) {
                    throw new ApiError(422, 'Исполнитель должен быть участником доски.');
                }
                $card->title = $input->text('title', 180);
                $query->update([
                    'title' => $card->title, 'content' => $input->text('content', 10000, false),
                    'label' => $label === '' ? null : $label, 'priority' => $input->integer('priority', 0, 3),
                    'due_date' => $input->date('due_date'), 'assignee_user_id' => $assignee,
                    'is_completed' => $input->flag('is_completed'), 'updated_datetime' => $this->db->raw('CURRENT_TIMESTAMP'),
                ]);
                break;
            case 'card-move':
                $this->moveCard($board, $card, $input->integer('column_id'), $input->optionalId('before_id'));
                break;
            case 'card-archive':
                $archived = $input->flag('archived');
                if ($archived === (bool) $card->is_archived) {
                    return [];
                }
                $query->update(['is_archived' => $archived]);
                $event = $archived ? 'card_archived' : 'card_restored';
                break;
            case 'card-delete':
                if (!$card->is_archived) {
                    throw new ApiError(409, 'Сначала архивируйте карточку.');
                }
                $query->delete();
                break;
            case 'comment':
                $this->db->table('card_comments')->insert([
                    'card_id' => $card->card_id, 'user_id' => $this->userId, 'body' => $input->text('body', 4000),
                ]);
                break;
            case 'check-create':
                $this->db->table('card_checklist_items')->insert([
                    'card_id' => $card->card_id, 'title' => $input->text('title', 255),
                ]);
                break;
            case 'check-toggle':
            case 'check-delete':
                $item = $this->db->table('card_checklist_items')->where('card_id', $card->card_id)
                    ->where('id', $input->integer('item_id'));
                if (!$item->exists()) {
                    throw new ApiError(404, 'Пункт не найден.');
                }
                if ($action === 'check-delete') {
                    $item->delete();
                } else {
                    $item->update(['done' => $input->flag('done')]);
                }
                break;
        }
        $this->activity($board, $event, $card->title);
        return [];
    }

    private function moveCard(object $board, object $card, int $columnId, ?int $before): void
    {
        $this->column($board, $columnId);
        $id = (int) $card->card_id;
        if ($before === $id && $columnId === (int) $card->column_id) {
            return;
        }
        $ids = $this->cards($board)->where('column_id', $columnId)->where('card_id', '!=', $id)
            ->orderBy('sort_index')->orderBy('card_id')->pluck('card_id')->map(fn ($id) => (int) $id)->all();
        $position = $before === null ? count($ids) : array_search($before, $ids, true);
        if ($position === false) {
            throw new ApiError(409, 'Позиция изменилась. Обновите доску и повторите перенос.');
        }
        array_splice($ids, $position, 0, [$id]);
        foreach ($ids as $index => $cardId) {
            $this->cards($board)->where('card_id', $cardId)->update(['column_id' => $columnId, 'sort_index' => $index]);
        }
    }

    private function createColumn(object $board, string $title): int
    {
        return $this->columns($board)->insertGetId([
            'board_id' => $board->board_id, 'title' => $title,
            'ordinal_position' => ($this->columns($board)->max('ordinal_position') ?? -1) + 1,
        ], 'column_id');
    }

    private function createCard(object $board, int $columnId, string $title, array $extras = []): int
    {
        return $this->cards($board)->insertGetId([
            'board_id' => $board->board_id, 'column_id' => $columnId, 'title' => $title,
            'author_user_id' => $this->userId,
            'sort_index' => ($this->cards($board)->where('column_id', $columnId)->max('sort_index') ?? -1) + 1,
        ] + $extras, 'card_id');
    }

    private function card(object $board, int $id): object
    {
        return $this->cards($board)->where('card_id', $id)->first()
            ?? throw new ApiError(404, 'Карточка не найдена.');
    }

    private function column(object $board, int $id): object
    {
        return $this->columns($board)->where('column_id', $id)->first()
            ?? throw new ApiError(404, 'Колонка не найдена.');
    }

    private function activity(object $board, string $action, string $subject): void
    {
        $this->db->table('board_activity')->insert([
            'board_id' => $board->board_id, 'user_id' => $this->userId, 'action' => $action, 'subject' => $subject,
        ]);
    }

    private function columns(object $board)
    {
        return $this->db->table('board_columns')->where('board_id', $board->board_id);
    }

    private function cards(object $board)
    {
        return $this->db->table('cards')->where('board_id', $board->board_id);
    }

    private function starQuery(object $board)
    {
        return $this->db->table('board_stars')->where('board_id', $board->board_id)->where('user_id', $this->userId);
    }
}
