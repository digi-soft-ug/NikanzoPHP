<?php

declare(strict_types=1);

namespace App\Model;

use PDO;

class Todo
{
    /** @var int|string|null */
    public $id;
    /** @var string */
    public $title;
    /** @var string */
    public $description;
    /** @var bool|int|string */
    public $completed;

    /**
     * @param int|string|null $id
     * @param string          $title
     * @param string          $description
     * @param bool|int|string $completed
     */
    public function __construct($id = null, $title = '', $description = '', $completed = false)
    {
        $this->id = $id;
        $this->title = $title;
        $this->description = $description;
        $this->completed = $completed;
    }

    /** @return list<self> */
    public static function all(PDO $db): array
    {
        $stmt = $db->query('SELECT * FROM todos');
        if ($stmt === false) {
            return [];
        }
        /** @var list<self> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, self::class);

        return $rows;
    }

    /** @param int|string $id */
    public static function find(PDO $db, $id): self|false
    {
        $stmt = $db->prepare('SELECT * FROM todos WHERE id = ?');
        $stmt->execute([$id]);
        // PROPS_LATE: run the constructor first, then assign the columns (otherwise its defaults overwrite the row)
        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, self::class);
        $todo = $stmt->fetch();

        return $todo instanceof self ? $todo : false;
    }

    public function save(PDO $db): bool
    {
        if ($this->id) {
            $stmt = $db->prepare('UPDATE todos SET title = ?, description = ?, completed = ? WHERE id = ?');
            return $stmt->execute([$this->title, $this->description, $this->completed, $this->id]);
        } else {
            $stmt = $db->prepare('INSERT INTO todos (title, description, completed) VALUES (?, ?, ?)');
            $result = $stmt->execute([$this->title, $this->description, $this->completed]);
            if ($result) {
                $lastId   = $db->lastInsertId();
                $this->id = $lastId === false ? null : $lastId;
            }
            return $result;
        }
    }

    public function delete(PDO $db): bool
    {
        if ($this->id) {
            $stmt = $db->prepare('DELETE FROM todos WHERE id = ?');
            return $stmt->execute([$this->id]);
        }
        return false;
    }
}
