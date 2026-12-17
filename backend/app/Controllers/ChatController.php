<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Validator;

final class ChatController extends BaseController
{
    private const MAX_LENGTH = 500;

    /**
     * GET /api/chat/messages?limit=50&after_id=0
     */
    public function messages(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $limit   = max(1, min(100, (int)($req->query['limit'] ?? 50)));
            $afterId = (int)($req->query['after_id'] ?? 0);

            $sql    = 'SELECT m.id, m.user_id, m.username, m.message, m.type, m.meta,
                              m.likes, m.is_pinned, m.created_at
                         FROM chat_messages m
                        WHERE m.is_deleted = 0';
            $params = [];

            if ($afterId > 0) {
                $sql .= ' AND m.id > :after';
                $params['after'] = $afterId;
                $sql .= " ORDER BY m.id ASC LIMIT {$limit}";
            } else {
                $sql .= " ORDER BY m.id DESC LIMIT {$limit}";
            }

            $rows = $this->db->fetchAll($sql, $params);

            if ($afterId <= 0) {
                $rows = array_reverse($rows);
            }

            Response::ok([
                'messages' => array_map([$this, 'format'], $rows),
                'count'    => count($rows),
            ]);
        });
    }

    /**
     * POST /api/chat/messages  { message, type? }
     */
    public function send(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);

            $v = Validator::make($req->body)
                ->required('message', 'Message')
                ->string('message', 1, self::MAX_LENGTH, 'Message');

            if ($v->fails()) {
                Response::error('Validation failed', 422, 'VALIDATION_ERROR', $v->errors());
                return;
            }

            $text = trim((string)$v->value('message'));
            $type = (string)($req->input('type') ?? 'text');
            if (!in_array($type, ['text', 'emoji', 'bet_share'], true)) {
                $type = 'text';
            }

            // Simple anti-spam: max 1 message per 2 seconds per user
            $recent = $this->db->scalar(
                'SELECT COUNT(*) FROM chat_messages
                  WHERE user_id = :uid AND created_at > DATE_SUB(NOW(), INTERVAL 2 SECOND)',
                ['uid' => (int)$user['id']]
            );
            if ((int)$recent > 0) {
                Response::error('You are sending messages too fast', 429, 'RATE_LIMITED');
                return;
            }

            $id = $this->db->insert('chat_messages', [
                'user_id'  => (int)$user['id'],
                'username' => (string)$user['username'],
                'message'  => $text,
                'type'     => $type,
                'meta'     => $req->input('meta') !== null
                    ? json_encode($req->input('meta'), JSON_UNESCAPED_UNICODE)
                    : null,
            ]);

            $row = $this->db->fetch('SELECT * FROM chat_messages WHERE id = :id', ['id' => $id]);

            Response::created($this->format($row ?? []));
        });
    }

    /**
     * POST /api/chat/messages/{id}/like
     */
    public function like(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);
            $id   = (int)($req->params['id'] ?? 0);

            $message = $this->db->fetch(
                'SELECT id, likes FROM chat_messages WHERE id = :id AND is_deleted = 0',
                ['id' => $id]
            );
            if (!$message) {
                Response::error('Message not found', 404, 'NOT_FOUND');
                return;
            }

            $existing = $this->db->fetch(
                'SELECT id FROM chat_likes WHERE message_id = :m AND user_id = :u',
                ['m' => $id, 'u' => (int)$user['id']]
            );

            if ($existing) {
                $this->db->delete('chat_likes', 'id = :id', ['id' => (int)$existing['id']]);
                $this->db->run(
                    'UPDATE chat_messages SET likes = GREATEST(0, likes - 1) WHERE id = :id',
                    ['id' => $id]
                );
                $liked = false;
            } else {
                $this->db->insert('chat_likes', ['message_id' => $id, 'user_id' => (int)$user['id']]);
                $this->db->run('UPDATE chat_messages SET likes = likes + 1 WHERE id = :id', ['id' => $id]);
                $liked = true;
            }

            $likes = (int)$this->db->scalar('SELECT likes FROM chat_messages WHERE id = :id', ['id' => $id]);

            Response::ok(['message_id' => $id, 'likes' => $likes, 'liked' => $liked]);
        });
    }

    /**
     * DELETE /api/chat/messages/{id}
     */
    public function remove(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);
            $id   = (int)($req->params['id'] ?? 0);

            $message = $this->db->fetch('SELECT * FROM chat_messages WHERE id = :id', ['id' => $id]);
            if (!$message) {
                Response::error('Message not found', 404, 'NOT_FOUND');
                return;
            }

            $isOwner = (int)$message['user_id'] === (int)$user['id'];
            $isAdmin = in_array($user['role'], ['admin', 'operator'], true);

            if (!$isOwner && !$isAdmin) {
                Response::error('You can only delete your own messages', 403, 'FORBIDDEN');
                return;
            }

            $this->db->run('UPDATE chat_messages SET is_deleted = 1 WHERE id = :id', ['id' => $id]);

            Response::ok(['message_id' => $id, 'deleted' => true]);
        });
    }

    private function format(array $row): array
    {
        return [
            'id'         => (int)($row['id'] ?? 0),
            'user_id'    => (int)($row['user_id'] ?? 0),
            'username'   => $row['username'] ?? '',
            'message'    => $row['message'] ?? '',
            'type'       => $row['type'] ?? 'text',
            'meta'       => isset($row['meta']) && $row['meta'] !== null
                ? json_decode((string)$row['meta'], true)
                : null,
            'likes'      => (int)($row['likes'] ?? 0),
            'is_pinned'  => (bool)($row['is_pinned'] ?? false),
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
