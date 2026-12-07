<?php

namespace App\Migration;

use App\Support\Db;

class JobRepository
{
    private const ACTIVE_STATUSES = ['queued', 'starting', 'backing_up', 'transferring', 'restoring'];

    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    public function create(array $course, int $categoryId): int
    {
        $now = gmdate('c');
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO jobs
                (source_courseid, shortname, fullname, category, categoryid, status, progress, step, log, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $course['id'],
            (string) $course['shortname'],
            (string) $course['fullname'],
            (string) ($course['category'] ?? ''),
            $categoryId,
            'queued',
            'Waiting in queue',
            '[' . $now . '] Queued for migration' . "\n",
            $now,
            $now,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function activeJobForCourse(int $courseId): ?array
    {
        $placeholders = implode(',', array_fill(0, count(self::ACTIVE_STATUSES), '?'));
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM jobs WHERE source_courseid = ? AND status IN (' . $placeholders . ') ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(array_merge([$courseId], self::ACTIVE_STATUSES));
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function update(int $id, array $fields): void
    {
        $allowed = [
            'status', 'progress', 'step', 'target_courseid', 'target_existed',
            'backup_path', 'error', 'log', 'started_at', 'finished_at', 'categoryid',
            'updated_at',
        ];
        $fields['updated_at'] = gmdate('c');
        $set = [];
        $values = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $set[] = $key . ' = ?';
            $values[] = $value;
        }
        if ($set === []) {
            return;
        }
        $values[] = $id;
        $stmt = $this->db->pdo()->prepare('UPDATE jobs SET ' . implode(', ', $set) . ' WHERE id = ?');
        $stmt->execute($values);
    }

    public function appendLog(int $id, string $line): void
    {
        $job = $this->find($id);
        if ($job === null) {
            return;
        }
        $stamp = gmdate('Y-m-d H:i:s');
        $log = (string) ($job['log'] ?? '');
        $log .= '[' . $stamp . '] ' . rtrim($line) . "\n";
        $this->update($id, ['log' => $log]);
    }

    public function claimNext(): ?array
    {
        $pdo = $this->db->pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->query(
                "SELECT * FROM jobs WHERE status = 'queued' ORDER BY id ASC LIMIT 1"
            );
            $row = $stmt->fetch();
            if ($row === false) {
                $pdo->exec('COMMIT');

                return null;
            }
            $update = $pdo->prepare("UPDATE jobs SET status = 'starting', started_at = ?, updated_at = ? WHERE id = ? AND status = 'queued'");
            $now = gmdate('c');
            $update->execute([$now, $now, $row['id']]);
            $pdo->exec('COMMIT');
            $row['status'] = 'starting';
            $row['started_at'] = $now;

            return $row;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public function recent(int $limit = 200): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM jobs ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function progressSnapshot(int $limit = 300): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, status, progress, step, target_courseid, error FROM jobs ORDER BY id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function latestJobsByCourse(): array
    {
        $sql = 'SELECT j.* FROM jobs j
                  JOIN (SELECT source_courseid, MAX(id) AS id FROM jobs GROUP BY source_courseid) latest
                    ON latest.id = j.id';
        $map = [];
        foreach ($this->db->pdo()->query($sql)->fetchAll() as $row) {
            $map[(int) $row['source_courseid']] = $row;
        }

        return $map;
    }

    public function queuedCount(): int
    {
        return (int) $this->db->pdo()->query("SELECT COUNT(*) FROM jobs WHERE status = 'queued'")->fetchColumn();
    }

    public function activeCount(): int
    {
        $placeholders = implode(',', array_fill(0, count(self::ACTIVE_STATUSES), '?'));
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM jobs WHERE status IN (' . $placeholders . ')');
        $stmt->execute(self::ACTIVE_STATUSES);

        return (int) $stmt->fetchColumn();
    }

    public function countsByStatus(): array
    {
        $rows = $this->db->pdo()->query('SELECT status, COUNT(*) AS total FROM jobs GROUP BY status')->fetchAll();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    public function retry(int $id): bool
    {
        $job = $this->find($id);
        if ($job === null || !in_array($job['status'], ['failed', 'cancelled'], true)) {
            return false;
        }
        $this->update($id, [
            'status' => 'queued',
            'progress' => 0,
            'step' => 'Re-queued',
            'error' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);
        $this->appendLog($id, 'Re-queued by operator');

        return true;
    }

    public function cancel(int $id): bool
    {
        $job = $this->find($id);
        if ($job === null || !in_array($job['status'], ['queued', 'failed'], true)) {
            return false;
        }
        $this->update($id, [
            'status' => 'cancelled',
            'step' => 'Cancelled',
            'finished_at' => gmdate('c'),
        ]);
        $this->appendLog($id, 'Cancelled by operator');

        return true;
    }

    public function delete(int $id): bool
    {
        $job = $this->find($id);
        if ($job === null || in_array($job['status'], self::ACTIVE_STATUSES, true)) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('DELETE FROM jobs WHERE id = ?');
        $stmt->execute([$id]);

        return true;
    }
}
