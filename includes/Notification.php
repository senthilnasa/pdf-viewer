<?php
/**
 * Notification System
 * PDF Viewer Platform
 *
 * Manages in-app notifications with email delivery support.
 */

class Notification
{
    public const TYPE_INFO = 'info';
    public const TYPE_SUCCESS = 'success';
    public const TYPE_WARNING = 'warning';
    public const TYPE_ERROR = 'error';
    public const TYPE_SECURITY = 'security';

    public static function create(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?string $actionUrl = null,
        ?int $expiresInHours = 30
    ): int {
        $expiresAt = $expiresInHours ? date('Y-m-d H:i:s', time() + ($expiresInHours * 3600)) : null;

        $id = Database::insert(
            'INSERT INTO notifications (user_id, type, title, message, action_url, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $type, $title, $message, $actionUrl, $expiresAt]
        );

        return (int)$id;
    }

    public static function getUnread(int $userId): array
    {
        return Database::fetchAll(
            'SELECT * FROM notifications
             WHERE user_id = ? AND read_at IS NULL
             AND (expires_at IS NULL OR expires_at > NOW())
             ORDER BY created_at DESC',
            [$userId]
        );
    }

    public static function getAll(int $userId, int $limit = 50): array
    {
        return Database::fetchAll(
            'SELECT * FROM notifications
             WHERE user_id = ? AND (expires_at IS NULL OR expires_at > NOW())
             ORDER BY created_at DESC LIMIT ?',
            [$userId, $limit]
        );
    }

    public static function getUnreadCount(int $userId): int
    {
        return (int)Database::fetchScalar(
            'SELECT COUNT(*) FROM notifications
             WHERE user_id = ? AND read_at IS NULL
             AND (expires_at IS NULL OR expires_at > NOW())',
            [$userId]
        );
    }

    public static function markAsRead(int $notificationId, int $userId): bool
    {
        Database::query(
            'UPDATE notifications SET read_at = NOW() WHERE id = ? AND user_id = ?',
            [$notificationId, $userId]
        );
        return true;
    }

    public static function markAllAsRead(int $userId): bool
    {
        Database::query(
            'UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL',
            [$userId]
        );
        return true;
    }

    public static function delete(int $notificationId, int $userId): bool
    {
        Database::query(
            'DELETE FROM notifications WHERE id = ? AND user_id = ?',
            [$notificationId, $userId]
        );
        return true;
    }

    public static function deleteExpired(): int
    {
        // Number of deleted rows (lastInsertId() is meaningless after a DELETE
        // and returned a string, violating the int return type)
        return Database::query('DELETE FROM notifications WHERE expires_at < NOW()')->rowCount();
    }

    // ---------------------------------------------------------------------
    // Event hooks — called from the places where things happen (AuditLog,
    // PDF share-link views, Auth). Notifications are a side effect: a failure
    // here must never break the action that triggered it.
    // ---------------------------------------------------------------------

    /** Lifetime of event notifications (30 days). */
    public const EVENT_TTL_HOURS = 720;

    /** create() that swallows errors (logged), for use inside other actions. */
    public static function notify(int $userId, string $type, string $title, string $message, ?string $actionUrl = null): void
    {
        if ($userId <= 0) return;
        try {
            self::create($userId, $type, mb_substr($title, 0, 255), $message, $actionUrl, self::EVENT_TTL_HOURS);
        } catch (Throwable $e) {
            error_log('Notification::notify failed: ' . $e->getMessage());
        }
    }

    /** Notify every active admin, optionally skipping one user (the actor). */
    public static function notifyAdmins(string $type, string $title, string $message, ?string $actionUrl = null, int $exceptUserId = 0): void
    {
        try {
            $ids = Database::fetchAll(
                "SELECT id FROM users WHERE role = 'admin' AND status = 'active' AND id != ?",
                [$exceptUserId]
            );
        } catch (Throwable $e) {
            error_log('Notification::notifyAdmins failed: ' . $e->getMessage());
            return;
        }
        foreach ($ids as $row) {
            self::notify((int)$row['id'], $type, $title, $message, $actionUrl);
        }
    }

    /**
     * Turn audit events into in-app notifications. AuditLog::log() is the one
     * place every admin action (upload, invite accepted, password / email /
     * role change …) already reports to, so hooking it here covers them all.
     * action_url values are relative to /admin/ (where they are rendered).
     */
    public static function fromAuditEvent(string $action, int $userId, string $resourceType, int $resourceId, array $metadata = []): void
    {
        try {
            $actorName = static function (int $id): string {
                $name = $id > 0 ? Database::fetchScalar('SELECT name FROM users WHERE id = ?', [$id]) : false;
                return $name !== false && $name !== null && $name !== '' ? (string)$name : 'A team member';
            };

            switch ($action) {
                case AuditLog::ACTION_PDF_UPLOADED:
                    $pdf = Database::fetchOne('SELECT title, slug FROM pdf_documents WHERE id = ?', [$resourceId]);
                    if (!$pdf) return;
                    $url = '../admin/pdfs.php?action=edit&id=' . $resourceId;
                    self::notify($userId, self::TYPE_SUCCESS, 'Upload complete',
                        "\"{$pdf['title']}\" was uploaded and is available at /pdf/{$pdf['slug']}.", $url);
                    self::notifyAdmins(self::TYPE_INFO, 'New document uploaded',
                        $actorName($userId) . " uploaded \"{$pdf['title']}\".", $url, $userId);
                    break;

                case AuditLog::ACTION_INVITATION_ACCEPTED:
                    $member = Database::fetchOne('SELECT name, email, role FROM users WHERE id = ?', [$resourceId ?: $userId]);
                    if (!$member) return;
                    self::notifyAdmins(self::TYPE_SUCCESS, 'Invitation accepted',
                        "{$member['name']} ({$member['email']}) accepted the invitation and joined as {$member['role']}.",
                        '../admin/team.php', $resourceId ?: $userId);
                    break;

                case AuditLog::ACTION_PASSWORD_CHANGED:
                    self::notify($userId, self::TYPE_SECURITY, 'Password changed',
                        'Your password was changed. If this wasn\'t you, reset your password and contact an administrator.',
                        '../admin/profile.php');
                    break;

                case AuditLog::ACTION_EMAIL_CHANGED:
                    self::notify($userId, self::TYPE_SECURITY, 'Email address changed',
                        'Your account email was changed to ' . ($metadata['new_email'] ?? 'a new address') . '.',
                        '../admin/profile.php');
                    break;

                case AuditLog::ACTION_USER_ROLE_CHANGED:
                    if ($resourceId > 0 && $resourceId !== $userId && !empty($metadata['new_role'])) {
                        self::notify($resourceId, self::TYPE_INFO, 'Your role changed',
                            $actorName($userId) . " changed your role to {$metadata['new_role']}.");
                    }
                    break;
            }
        } catch (Throwable $e) {
            error_log('Notification::fromAuditEvent failed: ' . $e->getMessage());
        }
    }

    public static function sendEmail(
        int $userId,
        string $subject,
        string $htmlBody,
        string $plainBody = ''
    ): array {
        $user = Database::fetchOne('SELECT email FROM users WHERE id = ?', [$userId]);
        if (!$user) {
            return ['success' => false, 'message' => 'User not found'];
        }

        return EmailManager::send(
            $user['email'],
            $subject,
            $htmlBody,
            $plainBody,
            [],
            emailProviderConfig()
        );
    }
}
