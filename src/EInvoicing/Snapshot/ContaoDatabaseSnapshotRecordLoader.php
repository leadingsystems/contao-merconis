<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

use Contao\Database;

final class ContaoDatabaseSnapshotRecordLoader implements EInvoicingSnapshotRecordLoader
{
    public function loadRecordById(string $table, int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        $record = Database::getInstance()
            ->prepare(sprintf('SELECT * FROM `%s` WHERE `id` = ?', $table))
            ->limit(1)
            ->execute($id)
            ->row();

        return is_array($record) ? $record : [];
    }
}
