<?php

declare(strict_types=1);

namespace WapplerSystems\Tag\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Merges duplicate sys_tag records (same title, pid and language) into a single
 * canonical tag. Re-points all sys_tag_record_mm references, retargets l10n_parent /
 * l10n_source pointers, soft-deletes the loser tags and recomputes the "items" counter.
 */
class MergeDuplicateTagsCommand extends Command
{
    private const MM_TABLE = 'sys_tag_record_mm';
    private const TAG_TABLE = 'sys_tag';

    protected function configure(): void
    {
        $this
            ->setDescription('Merge duplicate sys_tag records into a single canonical tag.')
            ->setHelp(
                'Finds tags that share the same title within the same storage page and language, '
                . 'picks the lowest uid as canonical winner, moves all sys_tag_record_mm relations '
                . 'to the winner, retargets l10n_parent/l10n_source references and soft-deletes '
                . 'the duplicate tags. Run with --dry-run first to inspect the plan.'
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be merged without writing.')
            ->addOption('case-sensitive', null, InputOption::VALUE_NONE, 'Treat differently-cased titles as distinct (default: case-insensitive).')
            ->addOption('trim', null, InputOption::VALUE_NONE, 'Also collapse titles that differ only in surrounding whitespace.')
            ->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Restrict to a single storage pid.')
            ->addOption('ignore-pid', null, InputOption::VALUE_NONE, 'Merge across storage pids (winner keeps its own pid).')
            ->addOption('ignore-language', null, InputOption::VALUE_NONE, 'Merge across languages (use with care).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Merge duplicate sys_tag records');

        $dryRun = (bool)$input->getOption('dry-run');
        $caseSensitive = (bool)$input->getOption('case-sensitive');
        $trim = (bool)$input->getOption('trim');
        $pidFilter = $input->getOption('pid');
        $ignorePid = (bool)$input->getOption('ignore-pid');
        $ignoreLang = (bool)$input->getOption('ignore-language');

        $duplicates = $this->findDuplicateGroups($caseSensitive, $trim, $pidFilter !== null ? (int)$pidFilter : null, $ignorePid, $ignoreLang);

        if ($duplicates === []) {
            $io->success('No duplicate tags found.');
            return Command::SUCCESS;
        }

        $io->writeln(sprintf('Found <info>%d</info> duplicate group(s).', count($duplicates)));

        $table = new Table($output);
        $table->setHeaders(['Title', 'Pid', 'Lang', 'Winner uid', 'Loser uids', 'MM rows moved']);

        $totalMerged = 0;
        $totalMmMoved = 0;
        $totalMmCollapsed = 0;

        foreach ($duplicates as $group) {
            $uids = $group['uids'];
            sort($uids, SORT_NUMERIC);
            $winner = (int)array_shift($uids);
            $losers = array_map('intval', $uids);

            $mmStats = $this->mergeMmRelations($winner, $losers, $dryRun);
            $this->retargetTranslationPointers($winner, $losers, $dryRun);

            if (!$dryRun) {
                $this->softDeleteTags($losers);
                $this->refreshItemsCount($winner);
            }

            $totalMerged += count($losers);
            $totalMmMoved += $mmStats['moved'];
            $totalMmCollapsed += $mmStats['collapsed'];

            $table->addRow([
                $group['display_title'],
                (string)$group['pid'],
                (string)$group['sys_language_uid'],
                (string)$winner,
                implode(', ', $losers),
                sprintf('%d moved, %d duplicates dropped', $mmStats['moved'], $mmStats['collapsed']),
            ]);
        }

        $table->render();

        $io->newLine();
        if ($dryRun) {
            $io->warning(sprintf(
                'Dry-run: would merge %d loser tag(s), move %d MM row(s), drop %d duplicate MM row(s). Re-run without --dry-run to apply.',
                $totalMerged,
                $totalMmMoved,
                $totalMmCollapsed
            ));
        } else {
            $io->success(sprintf(
                'Merged %d loser tag(s), moved %d MM row(s), dropped %d duplicate MM row(s).',
                $totalMerged,
                $totalMmMoved,
                $totalMmCollapsed
            ));
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<array{display_title:string,pid:int,sys_language_uid:int,uids:list<int>}>
     */
    private function findDuplicateGroups(
        bool $caseSensitive,
        bool $trim,
        ?int $pidFilter,
        bool $ignorePid,
        bool $ignoreLang
    ): array {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable(self::TAG_TABLE);
        $qb->getRestrictions()->removeAll();
        $qb->select('uid', 'pid', 'title', 'sys_language_uid')
            ->from(self::TAG_TABLE)
            ->where($qb->expr()->eq('deleted', $qb->createNamedParameter(0, Connection::PARAM_INT)));

        if ($pidFilter !== null) {
            $qb->andWhere($qb->expr()->eq('pid', $qb->createNamedParameter($pidFilter, Connection::PARAM_INT)));
        }

        $qb->orderBy('uid', 'ASC');

        $groups = [];
        foreach ($qb->executeQuery()->iterateAssociative() as $row) {
            $title = (string)$row['title'];
            $normalized = $trim ? trim($title) : $title;
            if ($normalized === '') {
                continue;
            }
            if (!$caseSensitive) {
                $normalized = mb_strtolower($normalized);
            }

            $key = sprintf(
                '%s|%s|%s',
                $normalized,
                $ignorePid ? '*' : (string)(int)$row['pid'],
                $ignoreLang ? '*' : (string)(int)$row['sys_language_uid']
            );

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'display_title' => $title,
                    'pid' => (int)$row['pid'],
                    'sys_language_uid' => (int)$row['sys_language_uid'],
                    'uids' => [],
                ];
            }
            $groups[$key]['uids'][] = (int)$row['uid'];
        }

        return array_values(array_filter($groups, static fn(array $g): bool => count($g['uids']) > 1));
    }

    /**
     * Move MM rows from losers to the winner. If a winner row with identical
     * (uid_foreign, tablenames, fieldname) already exists, the loser row is
     * dropped instead of relocated to avoid a unique relation duplicate.
     *
     * @param list<int> $losers
     * @return array{moved:int,collapsed:int}
     */
    private function mergeMmRelations(int $winner, array $losers, bool $dryRun): array
    {
        if ($losers === []) {
            return ['moved' => 0, 'collapsed' => 0];
        }

        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable(self::MM_TABLE);

        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable(self::MM_TABLE);
        $qb->select('uid_local', 'uid_foreign', 'tablenames', 'fieldname')
            ->from(self::MM_TABLE)
            ->where($qb->expr()->in('uid_local', $qb->createNamedParameter($losers, Connection::PARAM_INT_ARRAY)));
        $loserRows = $qb->executeQuery()->fetchAllAssociative();

        if ($loserRows === []) {
            return ['moved' => 0, 'collapsed' => 0];
        }

        $existingWinnerKeys = $this->loadWinnerRelationKeys($winner);

        $moved = 0;
        $collapsed = 0;

        foreach ($loserRows as $row) {
            $key = $this->mmKey((int)$row['uid_foreign'], (string)$row['tablenames'], (string)$row['fieldname']);
            $criteria = [
                'uid_local' => (int)$row['uid_local'],
                'uid_foreign' => (int)$row['uid_foreign'],
                'tablenames' => (string)$row['tablenames'],
                'fieldname' => (string)$row['fieldname'],
            ];

            if (isset($existingWinnerKeys[$key])) {
                $collapsed++;
                if (!$dryRun) {
                    $connection->delete(self::MM_TABLE, $criteria);
                }
                continue;
            }

            $moved++;
            $existingWinnerKeys[$key] = true;
            if (!$dryRun) {
                $connection->update(self::MM_TABLE, ['uid_local' => $winner], $criteria);
            }
        }

        return ['moved' => $moved, 'collapsed' => $collapsed];
    }

    /**
     * @return array<string,true>
     */
    private function loadWinnerRelationKeys(int $winner): array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable(self::MM_TABLE);
        $qb->select('uid_foreign', 'tablenames', 'fieldname')
            ->from(self::MM_TABLE)
            ->where($qb->expr()->eq('uid_local', $qb->createNamedParameter($winner, Connection::PARAM_INT)));

        $keys = [];
        foreach ($qb->executeQuery()->iterateAssociative() as $row) {
            $keys[$this->mmKey((int)$row['uid_foreign'], (string)$row['tablenames'], (string)$row['fieldname'])] = true;
        }
        return $keys;
    }

    private function mmKey(int $uidForeign, string $tablenames, string $fieldname): string
    {
        return $uidForeign . '|' . $tablenames . '|' . $fieldname;
    }

    /**
     * @param list<int> $losers
     */
    private function retargetTranslationPointers(int $winner, array $losers, bool $dryRun): void
    {
        if ($losers === [] || $dryRun) {
            return;
        }
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable(self::TAG_TABLE);

        foreach (['l10n_parent', 'l10n_source'] as $field) {
            $qb = $connection->createQueryBuilder();
            $qb->update(self::TAG_TABLE)
                ->set($field, (string)$winner, false)
                ->where($qb->expr()->in($field, $qb->createNamedParameter($losers, Connection::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
    }

    /**
     * @param list<int> $losers
     */
    private function softDeleteTags(array $losers): void
    {
        if ($losers === []) {
            return;
        }
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable(self::TAG_TABLE);
        $qb = $connection->createQueryBuilder();
        $qb->update(self::TAG_TABLE)
            ->set('deleted', '1', false)
            ->set('tstamp', (string)$GLOBALS['EXEC_TIME'], false)
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($losers, Connection::PARAM_INT_ARRAY)))
            ->executeStatement();
    }

    private function refreshItemsCount(int $winner): void
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable(self::MM_TABLE);
        $count = (int)$qb->count('*')
            ->from(self::MM_TABLE)
            ->where($qb->expr()->eq('uid_local', $qb->createNamedParameter($winner, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();

        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable(self::TAG_TABLE);
        $connection->update(self::TAG_TABLE, ['items' => $count], ['uid' => $winner]);
    }
}