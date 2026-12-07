<?php

namespace App\Moodle;

use App\Support\Db;
use App\Support\Settings;

class Catalog
{
    private Db $db;
    private Settings $settings;

    public function __construct(Db $db, Settings $settings)
    {
        $this->db = $db;
        $this->settings = $settings;
    }

    public function remoteSite(string $which, ?array $override = null): RemoteSite
    {
        $config = $override ?? $this->settings->site($which);

        return new RemoteSite($config);
    }

    /**
     * Pull the current course/category list from a Moodle site and cache it.
     *
     * @return array{release:string,courses:int,categories:int,synced_at:string}
     */
    public function sync(string $which, RemoteSite $site): array
    {
        $data = $site->listData();
        $categories = $data['categories'];
        $categoryNames = [];
        foreach ($categories as $category) {
            $categoryNames[(int) $category['id']] = (string) $category['name'];
        }

        $now = gmdate('c');
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare('DELETE FROM course_cache WHERE site = ?');
            $del->execute([$which]);
            $insert = $pdo->prepare(
                'INSERT INTO course_cache
                    (site, courseid, shortname, fullname, categoryid, category, visible, timemodified, enrolled, synced_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($data['courses'] as $course) {
                $insert->execute([
                    $which,
                    (int) $course['id'],
                    (string) $course['shortname'],
                    (string) $course['fullname'],
                    (int) $course['categoryid'],
                    $categoryNames[(int) $course['categoryid']] ?? '',
                    (int) $course['visible'],
                    (int) $course['timemodified'],
                    (int) ($course['enrolled'] ?? 0),
                    $now,
                ]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $this->settings->set($which . '_release', $data['release']);
        $this->settings->set($which . '_synced_at', $now);
        $this->settings->set($which . '_categories', json_encode($categories, JSON_UNESCAPED_UNICODE));

        return [
            'release' => $data['release'],
            'courses' => count($data['courses']),
            'categories' => count($categories),
            'synced_at' => $now,
        ];
    }

    public function courses(string $which): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM course_cache WHERE site = ? ORDER BY fullname COLLATE NOCASE ASC'
        );
        $stmt->execute([$which]);
        $rows = $stmt->fetchAll();

        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['courseid'],
                'shortname' => $row['shortname'],
                'fullname' => $row['fullname'],
                'categoryid' => (int) $row['categoryid'],
                'category' => $row['category'],
                'visible' => (int) $row['visible'],
                'timemodified' => (int) $row['timemodified'],
                'enrolled' => (int) $row['enrolled'],
                'synced_at' => $row['synced_at'],
            ];
        }, $rows);
    }

    public function categories(string $which): array
    {
        $raw = $this->settings->get($which . '_categories');
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function release(string $which): string
    {
        return (string) $this->settings->get($which . '_release', '');
    }

    public function syncedAt(string $which): ?string
    {
        return $this->settings->get($which . '_synced_at');
    }

    public function findByShortname(string $which, string $shortname): ?array
    {
        foreach ($this->courses($which) as $course) {
            if (strcasecmp($course['shortname'], $shortname) === 0) {
                return $course;
            }
        }

        return null;
    }

    public function courseById(string $which, int $id): ?array
    {
        foreach ($this->courses($which) as $course) {
            if ($course['id'] === $id) {
                return $course;
            }
        }

        return null;
    }

    public function hasCourses(string $which): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM course_cache WHERE site = ?');
        $stmt->execute([$which]);

        return (int) $stmt->fetchColumn() > 0;
    }
}
