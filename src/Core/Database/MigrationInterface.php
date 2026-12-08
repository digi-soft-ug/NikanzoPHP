<?php

declare(strict_types=1);

namespace Nikanzo\Core\Database;

use PDO;

/** One database migration. Lives in its own file so PSR-4 can autoload it before MigrationRunner has been used. */
interface MigrationInterface
{
    public function up(PDO $pdo): void;

    public function down(PDO $pdo): void;
}
