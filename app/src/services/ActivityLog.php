<?php
/** Append-only activity log (FR-22). Never stores secret clues. */
declare(strict_types=1);

final class ActivityLog
{
    public function __construct(private PDO $db) {}

    public function write(?int $userId, string $action, ?string $entityType = null, ?int $entityId = null, ?string $details = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO activity_log (User_ID, Action, Entity_Type, Entity_ID, Details)
             VALUES (:u, :a, :et, :eid, :d)'
        );
        $stmt->execute([
            ':u' => $userId,
            ':a' => $action,
            ':et' => $entityType,
            ':eid' => $entityId,
            // hard cap + never pass secret material to this method
            ':d' => $details !== null ? mb_substr($details, 0, 255) : null,
        ]);
    }
}
