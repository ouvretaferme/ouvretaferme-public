<?php
namespace data;

/**
 * Ce que `MigrationSchemaSentinel` reconnaît comme un premier temps : une colonne qu'un `ALTER TABLE`
 * ajoute à sa table, que rien ne retire, et pour un temps borné, ou une colonne qu'il a menée au type que la base
 * porte. Le cas qui a fait lier la table et la colonne dans la même instruction est celui d'un script qui touche deux tables
 * (`community/project/migration/2026-12-11-construire-unifie.php`).
 *
 * Et ce qu'elle reconnaît comme un retrait en attente : une colonne que la fiche dit « retirée du schéma » pour son
 * entité, à condition que MySQL n'exige pas la colonne à chaque insertion.
 *
 * Lancement : dev/test package=data file=MigrationFirstStep
 */
class MigrationFirstStepTest extends \Test {

	const TWO_TABLES = '
		\data\SchemaLib::exec(\'ALTER TABLE `\'.$base.\'`.`project` ADD COLUMN topic int unsigned DEFAULT NULL AFTER endsAt, ALGORITHM=INSTANT\');
		\data\SchemaLib::exec(\'ALTER TABLE `\'.$base.\'`.`forumBoard` ADD COLUMN nature enum(\\\'code\\\') DEFAULT NULL AFTER showHome, ALGORITHM=INSTANT\');
		\data\SchemaLib::exec(\'ALTER TABLE `\'.$base.\'`.`forumBoard` ADD UNIQUE KEY forumBoard_unique_1 (nature), ALGORITHM=INPLACE, LOCK=NONE\');
	';

	const CONSTANT = '
		const TABLE = \'aidSourceText\';
		\data\SchemaLib::exec(\'ALTER TABLE \'.$base.\'.\'.self::TABLE.\' ADD COLUMN url text NULL DEFAULT NULL AFTER source, ALGORITHM=INSTANT\');
	';

	public function testTableEtColonneDansLaMemeInstruction(): void {

		$this->assertTrue(MigrationSchemaSentinelTest::addsColumn(self::TWO_TABLES, 'project', 'topic'), 'project.topic, ajoutée à project');
		$this->assertTrue(MigrationSchemaSentinelTest::addsColumn(self::TWO_TABLES, 'forumBoard', 'nature'), 'forumBoard.nature, ajoutée à forumBoard');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn(self::TWO_TABLES, 'forumBoard', 'topic'), 'forumBoard.topic, ajoutée à une autre table du même script');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn(self::TWO_TABLES, 'project', 'nature'), 'project.nature, ajoutée à une autre table du même script');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn(self::TWO_TABLES, 'structure', 'nature'), 'structure.nature, table absente du script');

	}

	public function testFormesDeLaTable(): void {

		$this->assertTrue(MigrationSchemaSentinelTest::addsColumn(self::CONSTANT, 'aidSourceText', 'url'), 'table en constante du script');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn(str_replace("'aidSourceText'", "'aidSource'", self::CONSTANT), 'aidSourceText', 'url'), 'constante qui nomme une autre table');
		$this->assertTrue(MigrationSchemaSentinelTest::addsColumn("SchemaLib::exec('ALTER TABLE '.\$base.'.amapContract\n\t\tadd `saleDelay` int NULL, ALGORITHM=INSTANT');", 'amapContract', 'saleDelay'), 'table en clair sans accents graves, ADD sans COLUMN, minuscules, sur deux lignes');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn("SchemaLib::exec('ALTER TABLE `'.\$base.'`.`'.\$table.'` ADD COLUMN url text NULL');", 'aidSourceText', 'url'), 'table tirée d\'une variable');

	}

	public function testAjoutSeulement(): void {

		$drop = str_replace('ADD COLUMN', 'DROP COLUMN', self::CONSTANT);

		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn($drop, 'aidSourceText', 'url'), 'un retrait n\'ajoute pas');
		$this->assertTrue(MigrationSchemaSentinelTest::dropsColumn($drop, 'aidSourceText', 'url'), 'un retrait retire');
		$this->assertFalse(MigrationSchemaSentinelTest::dropsColumn(self::CONSTANT, 'aidSourceText', 'url'), 'un ajout ne retire pas');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn(self::CONSTANT, 'aidSourceText', 'urlPublic'), 'un autre nom qui commence pareil');
		$this->assertFalse(MigrationSchemaSentinelTest::addsColumn(self::CONSTANT, 'aidSourceText', 'ur'), 'un nom plus court');

	}

	public function testTypeDArrivee(): void {

		$source = '
			\data\SchemaLib::exec(\'ALTER TABLE `\'.$base.\'`.`quotationSector` MODIFY production int unsigned DEFAULT NULL\');
			\data\SchemaLib::exec(\'ALTER TABLE `\'.$base.\'`.`quotationProduct` MODIFY COLUMN `production` VARCHAR(255) NULL\');
		';

		$this->assertEquals('int', MigrationSchemaSentinelTest::modifiesColumnTo($source, 'quotationSector', 'production'), 'le type sans son signe');
		$this->assertEquals('varchar', MigrationSchemaSentinelTest::modifiesColumnTo($source, 'quotationProduct', 'production'), 'COLUMN, accents graves et capitales, sur l\'autre table du script');
		$this->assertEquals(NULL, MigrationSchemaSentinelTest::modifiesColumnTo($source, 'quotationSector', 'product'), 'un nom plus court');
		$this->assertEquals(NULL, MigrationSchemaSentinelTest::modifiesColumnTo(self::CONSTANT, 'aidSourceText', 'url'), 'un ajout ne change pas un type');

		$twice = $source.'\data\SchemaLib::exec(\'ALTER TABLE `\'.$base.\'`.`quotationSector` MODIFY production bigint unsigned DEFAULT NULL\');';
		$this->assertEquals('bigint', MigrationSchemaSentinelTest::modifiesColumnTo($twice, 'quotationSector', 'production'), 'la dernière instruction l\'emporte');

	}

	public function testRetraitDeclareParLaFiche(): void {

		$note = "# 2026-12-26 · Titre\n\n- Chantier : groupe\n"
			."- Entités : `structure\Community` (colonnes `shareSelling` et `hasSelling` de `structureCommunity`, retirées du schéma), `structure\Affiliation` (colonne `sharePrice`, retirée du schéma), `structure\Feature` (colonne `beta`, ajoutée)\n"
			."\nLa colonne `label` de `structure\Community` (`label`, retirée du schéma) se dit ici hors de l'en-tête.\n";

		$this->assertTrue(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Community', 'shareSelling'), 'première colonne de la liste');
		$this->assertTrue(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Community', 'hasSelling'), 'dernière colonne de la liste');
		$this->assertTrue(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Affiliation', 'sharePrice'), 'une seule colonne, au singulier');
		$this->assertFalse(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Community', 'sharePrice'), 'la colonne d\'une autre entité de la même fiche');
		$this->assertFalse(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Community', 'share'), 'un nom plus court');
		$this->assertFalse(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Feature', 'beta'), 'une colonne ajoutée');
		$this->assertFalse(MigrationSchemaSentinelTest::declaresRemoval($note, 'structure\Community', 'label'), 'un retrait dit hors de la ligne Entités');
		$this->assertFalse(MigrationSchemaSentinelTest::declaresRemoval("# Titre\n\nAucun en-tête.\n", 'structure\Community', 'shareSelling'), 'une fiche sans ligne Entités');

	}

	public function testColonneExigeeParMySQL(): void {

		$column = fn(string $nullable, ?string $default, string $extra = '') => ['IS_NULLABLE' => $nullable, 'COLUMN_DEFAULT' => $default, 'EXTRA' => $extra];

		$this->assertTrue(MigrationSchemaSentinelTest::isRequired($column('NO', NULL)), 'NOT NULL sans défaut');
		$this->assertFalse(MigrationSchemaSentinelTest::isRequired($column('NO', '0')), 'NOT NULL, défaut 0');
		$this->assertFalse(MigrationSchemaSentinelTest::isRequired($column('NO', '')), 'NOT NULL, défaut vide');
		$this->assertFalse(MigrationSchemaSentinelTest::isRequired($column('YES', NULL)), 'accepte NULL');
		$this->assertFalse(MigrationSchemaSentinelTest::isRequired($column('NO', NULL, 'auto_increment')), 'numérotée par la base');
		$this->assertFalse(MigrationSchemaSentinelTest::isRequired($column('NO', NULL, 'STORED GENERATED')), 'calculée par la base');

	}

	public function testDelaiBorne(): void {

		$this->assertTrue(MigrationSchemaSentinelTest::isFirstStepOver('migration/2026-11-01-colonne.php', '2026-11-20'), 'script antérieur à la limite');
		$this->assertFalse(MigrationSchemaSentinelTest::isFirstStepOver('migration/2026-11-20-colonne.php', '2026-11-20'), 'script du jour de la limite');
		$this->assertFalse(MigrationSchemaSentinelTest::isFirstStepOver('community/project/migration/2026-11-25-colonne.php', '2026-11-20'), 'script postérieur à la limite');

	}

}
?>
