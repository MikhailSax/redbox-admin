<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sides are named "А" and "Б" now: the second side was "В" (or "B" typed in Latin), which on the website reads as a Latin B.
 * "В", "В1", "А/В", "B" become "Б", "Б1", "А/Б", "Б"; a Latin "A" becomes the Cyrillic "А". A structure that already has
 * a side of the new name keeps its old one (sides "А", "Б", "В" stay three). The website requests' copies of the names
 * are renamed alike. In PHP rather than in SQL: REGEXP over Cyrillic differs between MySQL and MariaDB.
 */
final class Version20261207040000 extends AbstractMigration
{
    /** A side name made of side letters and numbers only: "В", "B2", "А/В"; "Ключевская" or "Север" is left as it is */
    private const LETTERS = '/^[АAБВBС]\d*(\/[АAБВBС]\d*)*$/u';

    private const RENAME = ['A' => 'А', 'B' => 'Б', 'В' => 'Б'];

    public function getDescription(): string
    {
        return 'Sides: the second one is "Б", not "В" or the Latin "B"';
    }

    public function up(Schema $schema): void
    {
        $this->rename(self::RENAME);
    }

    public function down(Schema $schema): void
    {
        // Back to the Cyrillic "В"; which sides were typed in Latin is not known any more
        $this->rename(['Б' => 'В']);
    }

    /** @param array<string, string> $letters */
    private function rename(array $letters): void
    {
        $sides = $this->connection->fetchAllAssociative('SELECT id, product_id, name FROM product_side');
        $names = [];
        foreach ($sides as $side) {
            $names[$side['product_id']][$side['name']] = true;
        }

        foreach ($sides as $side) {
            $old = $side['name'];
            $new = self::renamed($old, $letters);
            if (null === $new || isset($names[$side['product_id']][$new])) {
                continue;
            }
            $this->addSql('UPDATE product_side SET name = ? WHERE id = ?', [$new, $side['id']]);
            unset($names[$side['product_id']][$old]);
            $names[$side['product_id']][$new] = true;
        }

        foreach ($this->connection->fetchFirstColumn('SELECT DISTINCT side_name FROM lead_item WHERE side_name IS NOT NULL') as $old) {
            if (null !== $new = self::renamed($old, $letters)) {
                $this->addSql('UPDATE lead_item SET side_name = ? WHERE side_name = ?', [$new, $old]);
            }
        }
    }

    /** @param array<string, string> $letters */
    private static function renamed(string $name, array $letters): ?string
    {
        if (!preg_match(self::LETTERS, $name)) {
            return null;
        }
        $new = strtr($name, $letters);

        return $new !== $name ? $new : null;
    }
}
