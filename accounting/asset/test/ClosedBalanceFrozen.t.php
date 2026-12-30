<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Un terrain, un bien entièrement amorti à sa reprise ou un bien mis en service après la clôture n'a pas de dotation dans
 * l'exercice : après la clôture, sa fiche se modifiait encore, et le bilan clos ne lui correspondait plus.
 *
 * Elle se fige quand l'exercice clos, tenu en comptabilité, finit à la reprise ou après, et que la fiche existait à
 * l'heure de son archive de clôture, ou la veille d'une clôture d'avant les archives. Refermer archive de nouveau. Un FEC
 * déposé clos ne fige rien. La part conservée d'une vente partielle se juge sur la fiche dont elle vient.
 *
 * Rouvrir l'exercice la libère, sauf si un exercice clos plus ancien la porte aussi. La description reste modifiable à
 * l'écran, qui dit comment corriger le reste.
 *
 * Sans dotation, la seule mise en service se corrige encore, si l'ancienne date et la nouvelle tombent après la fin de
 * l'exercice clos.
 *
 * Le montant d'une immobilisation en cours reste modifiable : une limite connue, que ce test montre.
 *
 * Structure F1 du décor : les fiches se créent pendant que 2025 est ouvert, puis 2025 se clôt le 1er mars 2026.
 *
 * Lancement : dev/test package=asset file=ClosedBalanceFrozen
 */
class ClosedBalanceFrozenTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const NOW = '2026-06-15 12:00:00';
	const CLOSED = '2026-03-01';
	const ARCHIVED = '2026-03-01 11:30:00';

	const FROZEN = ['terrain', 'bien amorti', 'bien amorti à sa résiduelle', 'subvention', 'créé avant l\'archive', 'acquis le dernier jour', 'subvention sans plan', 'en partie amorti', 'en service le dernier jour', 'en service après la clôture', 'dotation manquante', 'subvention sans reprise'];
	const EDITABLE = ['en cours', 'créé après la clôture', 'acquis après l\'exercice', 'repris après l\'exercice'];

	const MENU_REOPEN = "Cette immobilisation figure au bilan d'un exercice clôturé. Pour corriger la fiche, rouvrez l'exercice 2025.";
	const MENU_LAND = "Cette immobilisation figure au bilan d'un exercice clôturé. Enregistrez la correction dans l'exercice en cours et rattachez cette écriture à la fiche en dépense complémentaire.";
	const MENU_AMORTIZED = "Cette immobilisation figure au bilan d'un exercice clôturé. Enregistrez la correction dans l'exercice en cours. La fiche gardera ses montants.";
	const MENU_GRANT_REOPEN = "Cette subvention figure au bilan d'un exercice clôturé. Pour corriger la fiche, rouvrez l'exercice 2025.";
	const MENU_GRANT = "Cette subvention figure au bilan d'un exercice clôturé. Enregistrez la correction dans l'exercice en cours. La fiche gardera ses montants.";

	const MENU_START = "Cette immobilisation figure au bilan d'un exercice clôturé. Vous pouvez encore changer sa date de mise en service. ";
	const MENU_START_REOPEN = self::MENU_START."Pour corriger la fiche, rouvrez l'exercice 2025.";
	const MENU_START_CLOSED = self::MENU_START."Enregistrez la correction dans l'exercice en cours. La fiche gardera ses montants.";

	const NEW = ['value' => 3600.0, 'acquisitionDate' => '2025-12-15', 'startDate' => '2026-05-01'];
	const GRANT = ['accountNumber' => '131', 'accountLabel' => '13100000'];
	const LAND = ['accountNumber' => '211', 'accountLabel' => '21100000', 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		\user\ConnectionLib::setOnline(AssetFixtureTest::getUserByStructure($this->eStructure)); // Le menu lit les droits

	}

	/**
	 * Une comptabilité avec et sans TVA, à l'engagement puis en trésorerie, et le livre des recettes. 2025 s'y ouvre : la
	 * date de reprise d'une fiche est celle d'un exercice ouvert.
	 */
	private function setTenue(string $accountingMode, bool $hasVat, string $accountingType): string {

		$this->setRegime($accountingMode, $hasVat);

		\financialYear\FinancialYear::model()->whereId('>', 0)->update(['accountingType' => $accountingType]);
		\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2024'), ['closeDate' => '2025-03-01']); // Avant la saisie des fiches
		\financialYear\Archive::model()->whereFinancialYear($this->findFinancialYearByYear('2024'))->update(['createdAt' => '2025-03-01 11:30:00']);
		$this->setClosing(\financialYear\FinancialYear::OPEN);

		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

		return $accountingType.', '.self::getRegimeLabel($accountingMode, $hasVat);

	}

	private function eachAccounting(): \Generator {

		yield $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::ACCRUAL);
		yield $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, FALSE, \financialYear\FinancialYear::CASH);

	}

	/** Sans la clôture du produit, qui doterait les autres fiches du décor : seuls son statut, son jour et son archive comptent ici. */
	private function setClosing(string $status): void {

		$eFinancialYear = $this->findFinancialYearByYear('2025');

		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => $status, 'closeDate' => self::CLOSED]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\financialYear\Archive::model()->whereFinancialYear($eFinancialYear)->delete();

		if($status === \financialYear\FinancialYear::CLOSE) {
			$this->createArchive(\financialYear\Archive::CLOSING);
		}

	}

	/** Sans ArchiveLib::create(), qui en écrit aussi les documents : seule compte la ligne, que chaque clôture au réel laisse. */
	private function createArchive(string $reason, string $createdAt = self::ARCHIVED): void {

		$eArchive = new \financialYear\Archive([
			'reason' => $reason,
			'financialYear' => $this->findFinancialYearByYear('2025'),
			'from' => '2025-01-01',
			'to' => '2025-12-31',
			'createdAt' => $createdAt,
			'createdBy' => AssetFixtureTest::getUserByStructure($this->eStructure),
		]);

		\financialYear\Archive::model()->insert($eArchive);

	}

	/** Les fiches du cas, saisies par build() avant la clôture, puis datées. */
	private function createAssets(): array {

		$eFinancialYear = $this->findFinancialYearByYear('2025');
		$amortized = ['acquisitionDate' => '2015-01-01', 'startDate' => '2015-01-01', 'resumeDate' => '2025-01-01', 'value' => 12000.0];
		$old = ['acquisitionDate' => '2015-01-01', 'startDate' => '2015-01-01'];

		$assets = [
			'terrain' => self::LAND + $old,
			'bien amorti' => ['economicAmortization' => 12000.0] + $amortized,
			'bien amorti à sa résiduelle' => ['economicAmortization' => 10000.0, 'residualValue' => 2000.0] + $amortized,
			'subvention' => ['accountNumber' => '131', 'accountLabel' => '13100000', 'economicAmortization' => 12000.0] + $amortized,
			'créé avant l\'archive' => self::LAND + $old,
			'acquis le dernier jour' => self::LAND + ['acquisitionDate' => '2025-12-31', 'startDate' => '2025-12-31'],
			'subvention sans plan' => ['accountNumber' => '131', 'accountLabel' => '13100000'] + self::LAND + $old,
			'en partie amorti' => ['economicAmortization' => 11999.99] + $amortized,
			'en service le dernier jour' => ['acquisitionDate' => '2025-12-31', 'startDate' => '2025-12-31'] + self::NEW,
			'en service après la clôture' => self::NEW,
			'dotation manquante' => ['acquisitionDate' => '2025-10-01', 'startDate' => '2025-10-01'] + self::NEW,
			'subvention sans reprise' => self::GRANT + self::NEW,
			// Sans date d'acquisition, que build() lui retire : sa date de reprise, que donne l'import d'un fichier, la situe
			'en cours' => ['accountNumber' => '231', 'accountLabel' => '23100000', 'resumeDate' => '2025-01-01'] + self::LAND + $old,
			'créé après la clôture' => self::LAND + $old,
			'acquis après l\'exercice' => self::LAND + ['acquisitionDate' => '2026-01-01', 'startDate' => '2026-01-01'],
			'repris après l\'exercice' => ['economicAmortization' => 12000.0, 'resumeDate' => '2026-01-01'] + $amortized,
		];

		$this->assertEquals([...self::FROZEN, ...self::EDITABLE], array_keys($assets), 'chaque fiche a son attendu');

		foreach($assets as $name => $values) {

			$eAsset = AssetFixtureTest::asset($eFinancialYear, $values + ['description' => $name]);

			// Le jour de la saisie, que le schéma pose seul
			Asset::model()->whereId($eAsset['id'])->update(['createdAt' => match($name) {
				'créé avant l\'archive' => self::ARCHIVED,
				'créé après la clôture' => '2026-03-01 11:30:01',
				default => '2026-02-10 09:00:00',
			}]);

			$assets[$name] = AssetLib::getById($eAsset['id']);

		}

		$this->assertEquals(Asset::WAITING, $assets['en cours']['status'], 'l\'immobilisation en cours attend sa mise en service');

		return $assets;

	}

	/** Les fiches que l'état présent fige, en base, et la même réponse lue en une fois pour les écarts du bilan. */
	private function assertFrozen(array $expected, array $assets, string $label): void {

		$assets = array_map(fn(Asset $eAsset) => AssetLib::getById($eAsset['id']), $assets);

		foreach([
			'la modification' => fn(Asset $eAsset) => $eAsset->acceptUpdateAll(),
			'la suppression' => fn(Asset $eAsset) => $eAsset->acceptDelete(),
			'la purge' => fn(Asset $eAsset) => $eAsset->acceptPurge(),
		] as $gesture => $accept) {
			$this->assertEquals($expected, array_keys(array_filter($assets, fn(Asset $eAsset) => $accept($eAsset) === FALSE)), $label.$gesture);
		}

		$ids = array_map(fn(Asset $eAsset) => $eAsset['id'], $assets);
		$frozen = new \ReflectionMethod(AssetLib::class, 'getFrozenIds')->invoke(NULL, array_combine($ids, $assets));

		$this->assertEquals($expected, array_keys(array_filter($ids, fn(int $id) => in_array($id, $frozen))), $label.'les écarts du bilan');

	}

	private function replay(string $name, string $method, array $input): \Throwable {

		$address = ['financialYear' => \structure\Structure::getConnected()['eFinancialYear']['id']];

		return $this->replayPage('asset/index', $name, $method, AssetFixtureTest::getUserByStructure($this->eStructure), $input + ['structure' => $this->eStructure['id']] + (($method === 'GET') ? $address : []), address: ($method === 'GET') ? [] : $address);

	}

	public function testAnAssetIsFrozenByTheClosedYearOnly(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createAssets();

			$this->assertFrozen([], $assets, $regime.'exercice ouvert, ');

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$this->assertFrozen(self::FROZEN, $assets, $regime.'exercice clos, ');

			// Une seconde archive de clôture : la plus récente compte
			$this->createArchive(\financialYear\Archive::CLOSING, '2026-03-05 09:00:00');

			$this->assertFrozen(array_values(array_intersect(array_keys($assets), [...self::FROZEN, 'créé après la clôture'])), $assets, $regime.'deux archives, ');

			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));

			$this->assertFrozen([], $assets, $regime.'exercice rouvert, ');

		}

	}

	/**
	 * Deux exercices clos portent la fiche saisie avant la première clôture : le dernier rouvert, elle reste figée, et le
	 * plus ancien ne se rouvre plus. Le menu ne propose de rouvrir 2025 que pour la fiche saisie entre les deux, qu'il est
	 * seul à figer, même si 2024 est clos aussi.
	 */
	public function testTheOlderClosedYearStillFreezes(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = [
				'avant les deux clôtures' => AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), self::LAND + ['acquisitionDate' => '2015-01-01', 'startDate' => '2015-01-01']),
				'entre les deux' => AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), self::LAND + ['acquisitionDate' => '2015-01-01', 'startDate' => '2015-01-01']),
			];

			// Le jour de la saisie, que le schéma pose seul : 2024 est clos le 1er mars 2025
			Asset::model()->whereId($assets['avant les deux clôtures']['id'])->update(['createdAt' => '2025-02-10 09:00:00']);
			Asset::model()->whereId($assets['entre les deux']['id'])->update(['createdAt' => '2026-02-10 09:00:00']);

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$this->assertFrozen(array_keys($assets), $assets, $regime.'deux exercices clos, ');

			foreach([TRUE, FALSE] as $isReopenable) {

				$this->setReopenable($isReopenable);

				$label = $regime.($isReopenable ? '2025 rouvrable, ' : '2025 non rouvrable, ');

				$this->assertFalse($this->findFinancialYearByYear('2024')->acceptReOpen(), $label.'2024 ne se rouvre jamais');
				$this->assertEquals([self::MENU_LAND], $this->getAlerts($this->getMenu($assets['avant les deux clôtures'])), $label.'figée par deux exercices');
				$this->assertEquals([$isReopenable ? self::MENU_REOPEN : self::MENU_LAND], $this->getAlerts($this->getMenu($assets['entre les deux'])), $label.'figée par 2025 seul');

			}

			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));

			$this->assertFrozen(['avant les deux clôtures'], $assets, $regime.'le dernier rouvert, ');
			$this->assertFalse($this->findFinancialYearByYear('2024')->acceptReOpen(), $regime.'le plus ancien ne se rouvre pas');

		}

	}

	/**
	 * Un FEC déposé clos n'arrête pas son bilan sur les fiches : celles d'avant et d'après lui, le même jour et le
	 * lendemain, restent libres. L'import clôt par son propre code, qui date la clôture du jour réel.
	 *
	 * L'exercice refermé ensuite dans Ouvretaferme y est arrêté, et son archive fige les fiches qui existent à cette heure.
	 */
	public function testAnImportFreezesNothing(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createLands(['la veille', 'avant le fichier', 'après le fichier', 'le lendemain']);

			$this->resetClosing();
			$this->closeByImport([$this->createImport()]);
			$this->setCreatedAt($assets);

			$this->assertFrozen([], $assets, $regime.'clos par un fichier, ');

			$this->createArchive(\financialYear\Archive::MANUAL, date('Y-m-d H:i:s', strtotime('+ 2 days')));

			$this->assertFrozen([], $assets, $regime.'clos par un fichier, archivé ensuite à la demande, ');

			$this->reclose();

			$this->assertFrozen(['la veille', 'avant le fichier'], $assets, $regime.'refermé, ');

			// Le dernier de deux fichiers clôt, le premier est terminé depuis des jours
			$this->resetClosing();
			$this->closeByImport([$this->createImport(updatedAt: '2026-02-20 09:00:00'), $this->createImport()]);

			$this->assertFrozen([], $assets, $regime.'clos par deux fichiers, ');

		}

	}

	/** Un fichier est là, mais c'est Ouvretaferme qui a clos, et l'heure de son archive décide. */
	public function testAClosingAfterAnImportFreezes(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createLands(['la veille', 'avant le fichier', 'après le fichier', 'le lendemain']);

			foreach([
				'un fichier déséquilibré, laissé ouvert' => \financialYear\Import::DONE,
				'un fichier retiré' => \financialYear\Import::WITHDRAWN,
			] as $name => $status) {

				$this->resetClosing();
				$this->createImport($status);

				$this->setClosing(\financialYear\FinancialYear::CLOSE);
				$this->setCreatedAt($assets);

				$this->assertFrozen(['la veille', 'avant le fichier'], $assets, $regime.$name.', ');

			}

		}

	}

	/** Avant le 08/05/2026, une clôture ne laissait pas d'archive : une fiche de la veille y était, une fiche du jour ne se sait pas. */
	public function testAClosingBeforeTheArchivesFreezes(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createLands(['la veille', 'avant le fichier', 'après le fichier', 'le lendemain']);

			foreach([
				'sans fichier' => fn() => NULL,
				'archivé ensuite à la demande' => fn() => $this->createArchive(\financialYear\Archive::MANUAL),
				'un fichier retiré' => fn() => $this->createImport(\financialYear\Import::WITHDRAWN),
				'un fichier déposé ouvert' => fn() => $this->createImport(financialYearStatus: \financialYear\Import::OPEN),
			] as $name => $create) {

				$this->resetClosing();
				$this->setClosing(\financialYear\FinancialYear::CLOSE);

				\financialYear\Archive::model()->whereFinancialYear($this->findFinancialYearByYear('2025'))->delete();
				$create();

				$this->setCreatedAt($assets);

				$this->assertFrozen(['la veille'], $assets, $regime.$name.', ');

			}

		}

	}

	/**
	 * Refermer archive l'exercice : la fiche saisie pendant la réouverture est à son bilan. Chaque refermeture a son archive,
	 * qui fige ce qui a été saisi depuis la précédente. Une fiche reprise après l'exercice n'y est jamais.
	 */
	public function testAnAssetOfTheReopeningFreezes(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createLands(['la veille', 'première réouverture', 'seconde réouverture', 'après la dernière refermeture']);
			$assets['repris après l\'exercice'] = AssetFixtureTest::asset($this->findFinancialYearByYear('2026'), ['acquisitionDate' => '2015-01-01', 'startDate' => '2015-01-01', 'resumeDate' => '2026-01-01', 'economicAmortization' => 1200.0]);

			// Le moment de la saisie, que le schéma pose seul
			foreach(['2026-02-28 18:00:00', '2026-03-02 09:00:00', '2026-03-12 09:00:00', date('Y-m-d H:i:s', strtotime('+ 1 day')), '2026-03-02 09:00:00'] as $position => $createdAt) {
				Asset::model()->whereId(array_values($assets)[$position]['id'])->update(['createdAt' => $createdAt]);
			}

			$this->setClosing(\financialYear\FinancialYear::CLOSE);
			$this->assertFrozen(['la veille'], $assets, $regime.'clos, ');

			$this->reclose();
			\financialYear\Archive::model()->whereFinancialYear($this->findFinancialYearByYear('2025'))->where('createdAt', '>', self::ARCHIVED)->update(['createdAt' => '2026-03-10 09:00:00']);

			$this->assertFrozen(['la veille', 'première réouverture'], $assets, $regime.'refermé, ');

			$this->reclose();
			$this->assertFrozen(['la veille', 'première réouverture', 'seconde réouverture'], $assets, $regime.'refermé deux fois, ');

		}

	}

	/** La moitié d'un bien, vendue en 2026. Rend la part conservée. */
	private function sellHalf(Asset $eAsset, string $date = '2026-06-01'): Asset {

		\structure\Structure::getConnected()['eFinancialYear'] = $this->findFinancialYearByYear('2026');

		$eAssetWhole = AssetLib::getById($eAsset['id']);

		AssetLib::disposePartially($eAssetWhole, (float)$eAssetWhole['value'] / 2, ['disposalReason' => Asset::SALE, 'endedDate' => $date, 'amountSold' => 100.0, 'vatRate' => '0'], simulate: FALSE);

		return AssetLib::getById(Asset::model()->select('id')->whereSplitFrom($eAsset)->get()['id']);

	}

	/**
	 * La part conservée naît le jour de la vente, après le bilan clos, mais sa valeur y était dans la fiche d'origine. Elle se
	 * fige avec elle, de vente en vente, et reste libre quand la fiche d'origine l'est. Une subvention ne se cède pas
	 * (`Asset::acceptDispose()`) et n'a donc pas de part.
	 */
	public function testAKeptPartFollowsItsOrigin(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createAssets();

			$eAmortization = new Amortization(['asset' => $assets['en partie amorti'], 'amount' => 0.01, 'type' => Amortization::ECONOMIC, 'date' => '2025-12-31', 'financialYear' => $this->findFinancialYearByYear('2025')]);
			Amortization::model()->insert($eAmortization); // Sans build() : la ligne qu'une clôture écrit

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$parts = ['fiche entière' => $assets['bien amorti à sa résiduelle']];

			foreach(['terrain', 'bien amorti', 'en partie amorti', 'en service après la clôture', 'créé après la clôture', 'acquis après l\'exercice'] as $name) {
				$parts[$name] = $this->sellHalf($assets[$name]);
				$this->assertEquals((float)$assets[$name]['value'] / 2, (float)$parts[$name]['value'], $regime.$name.', la moitié reste');
			}

			$parts['part d\'une part'] = $this->sellHalf($this->sellHalf($assets['créé avant l\'archive']));
			$parts['part d\'une part libre'] = $this->sellHalf($this->sellHalf(AssetFixtureTest::asset($this->findFinancialYearByYear('2026'), self::LAND)));

			$frozen = ['fiche entière', 'terrain', 'bien amorti', 'en partie amorti', 'en service après la clôture', 'part d\'une part'];

			$this->assertFrozen($frozen, $parts, $regime.'2025 clos, ');

			$eFinancialYear = $this->findFinancialYearByYear('2026');

			\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2099-03-01']); // Après la saisie de la fiche de 2026, au jour réel
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertFrozen(array_keys($parts), $parts, $regime.'2026 clos aussi, ');

			\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));

			$this->assertFrozen([], $parts, $regime.'2025 rouvert, ');

			\financialYear\ClosingLib::reclose($this->findFinancialYearByYear('2025'));

			$this->assertFrozen(array_values(array_diff(array_keys($parts), ['acquis après l\'exercice', 'part d\'une part libre'])), $parts, $regime.'2025 refermé, ');

		}

	}

	/** Un FEC déposé clos ne fige pas la fiche d'origine, donc pas sa part, jusqu'à la refermeture dans Ouvretaferme. */
	public function testAKeptPartOfAnImportedYearIsFree(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createLands(['la veille']);

			$this->resetClosing();
			$this->closeByImport([$this->createImport()]);
			$this->setCreatedAt($assets);

			$parts = ['part' => $this->sellHalf($assets['la veille'])];

			$this->assertFrozen([], $parts, $regime.'clos par un fichier, ');

			$this->reclose();

			$this->assertFrozen(['part'], $parts, $regime.'refermé, ');

		}

	}

	/**
	 * L'erreur est dans la vente : le menu ne propose jamais de rouvrir l'exercice clos, même quand il se rouvre. Sa mise
	 * en service ne se corrige que si la vente l'a précédée sans rien doter, ni au comptable ni au fiscal. L'API refuse.
	 */
	public function testAKeptPartIsNeverCorrectedByReopening(): void {

		foreach($this->eachAccounting() as $regime) {

			\user\ConnectionLib::setOnline(AssetFixtureTest::getUserByStructure($this->eStructure)); // Le menu lit les droits, et l'appel d'API du régime précédent a changé l'utilisateur

			$assets = $this->createAssets();

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$sell = function(array $values, string $date): Asset {

				$eAsset = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), $values + self::NEW);

				Asset::model()->whereId($eAsset['id'])->update(['createdAt' => '2026-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul

				return $this->sellHalf($eAsset, $date);

			};

			$parts = [
				'terrain' => [$this->sellHalf($assets['terrain']), self::MENU_LAND],
				'bien amorti' => [$this->sellHalf($assets['bien amorti']), self::MENU_AMORTIZED],
				'vendue en service' => [$this->sellHalf($assets['en service après la clôture']), self::MENU_AMORTIZED],
				'en service avant la vente' => [$sell(['startDate' => '2026-03-01'], '2026-06-15'), self::MENU_AMORTIZED],
				'en service le jour de la vente' => [$sell(['startDate' => '2026-06-15'], '2026-06-15'), self::MENU_AMORTIZED],
				'en service après la vente' => [$sell(['startDate' => '2027-02-01'], '2026-06-15'), self::MENU_START_CLOSED],
				// Un dégressif se dote dès l'acquisition, au comptable comme au fiscal
				'cumul économique avant la mise en service' => [$sell(['startDate' => '2027-02-01', 'economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE], '2026-06-15'), self::MENU_AMORTIZED],
				'cumul fiscal seul' => [$sell(['startDate' => '2027-02-01', 'fiscalMode' => Asset::DEGRESSIVE, 'isExcess' => TRUE], '2026-06-15'), self::MENU_AMORTIZED],
			];

			foreach($parts as $name => [$eAsset, $menu]) {

				foreach([TRUE, FALSE] as $isReopenable) {

					$this->setReopenable($isReopenable);
					$this->assertEquals([$menu], $this->getAlerts($this->getMenu($eAsset)), $regime.$name.($isReopenable ? ', 2025 rouvrable' : ', 2025 non rouvrable'));

				}

			}

			// Après les menus : l'appel d'API change l'utilisateur en ligne
			foreach($parts as $name => [$eAsset, $menu]) {

				$response = $this->callApi('PUT', 'asset/{id}', ['properties' => ['value'], 'value' => 5.0], ['id' => $eAsset['id']]);
				$this->assertEquals([412, 'accept_update_all', (float)$eAsset['value']], [$response['status'], $response['body'][0]['code'] ?? NULL, (float)AssetLib::getById($eAsset['id'])['value']], $regime.$name.', l\'API : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

				$isStartDateFree = ($menu === self::MENU_START_CLOSED);
				$this->assertEquals($isStartDateFree ? \ReloadLayerAction::class : \NotExpectedAction::class, $this->postStartDate($eAsset, '2027-03-01'), $regime.$name.', la mise en service');

			}

		}

	}

	/** Une fiche libre parce que son exercice est importé reste dans les écarts du bilan, qui la disent modifiable. */
	public function testAnImportedYearKeepsItsDiscrepancy(): void {

		foreach($this->eachAccounting() as $regime) {

			['la veille' => $eAsset] = $assets = $this->createLands(['la veille']);

			$read = function() use($eAsset): array {

				$eFinancialYear = $this->findFinancialYearByYear('2025');
				$cAsset = AssetLib::getAssetsByFinancialYear($eFinancialYear);
				$discrepancy = AssetLib::fillUpdatable($eFinancialYear, AssetLib::getBrutDiscrepancies($eFinancialYear, $cAsset), $cAsset)['211'] ?? NULL;

				return ($discrepancy === NULL) ? [] : [$discrepancy['gap'], $discrepancy['isUpdatable'], $discrepancy['isFrozen'], in_array($eAsset['id'], $discrepancy['cAsset']->getIds())];

			};

			$this->resetClosing();
			$this->closeByImport([$this->createImport()]);
			$this->setCreatedAt($assets);

			$this->assertEquals([(float)$eAsset['value'], TRUE, FALSE, TRUE], $read(), $regime.'clos par un fichier');

			$this->resetClosing();
			$this->setClosing(\financialYear\FinancialYear::CLOSE);
			$this->setCreatedAt($assets);

			$this->assertEquals([(float)$eAsset['value'], FALSE, TRUE, TRUE], $read(), $regime.'clos dans Ouvretaferme');

			Asset::model()->delete($eAsset); // L'écart du régime suivant ne porte que son terrain

		}

	}

	/** L'origine supprimée hors de l'écran, qui ne le permet pas : la part se juge sur ses dates, et 2026 clos la fige. */
	public function testAKeptPartWithoutItsOriginIsJudgedOnItself(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createLands(['la veille']);

			$this->setClosing(\financialYear\FinancialYear::CLOSE);
			$this->setCreatedAt($assets);

			$parts = ['part' => $this->sellHalf($assets['la veille'])];

			$this->assertFrozen(['part'], $parts, $regime.'avec son origine, ');

			Asset::model()->delete($assets['la veille']);

			$this->assertFrozen([], $parts, $regime.'sans elle, 2025 clos, ');

			\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2099-03-01']); // Après la saisie de la part, au jour réel
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertFrozen(['part'], $parts, $regime.'sans elle, 2026 clos, ');

			\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		}

	}

	/**
	 * Une serre vendue à moitié le 15 juin 2026, avant sa mise en service : la vente n'a rien doté, en comptabilité quand la
	 * mise en service est prévue l'année d'après, au livre des recettes dans tous les cas. La date se corrige tant qu'elle
	 * reste après la vente. Un terrain n'a pas de dotation, et seul son bilan clos borne la sienne.
	 */
	public function testTheStartDateOfAKeptPartStaysAfterTheSale(): void {

		foreach($this->eachAccounting() as $regime) {

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$eFinancialYear = $this->findFinancialYearByYear('2026');
			$accounting = $eFinancialYear->extracts(['accountingMode', 'accountingType']);

			foreach([
				'' => ['2027-02-01', $accounting],
				'livre des recettes en 2026, ' => ['2026-09-01', ['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS, 'accountingType' => \financialYear\FinancialYear::CASH]],
			] as $mode => [$startDate, $values]) {

				$this->setMode($eFinancialYear, $values);

				$parts = [];

				foreach(['serre' => [], 'terrain' => self::LAND] as $name => $asset) {

					$eAsset = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), ['startDate' => $startDate] + $asset + self::NEW);

					Asset::model()->whereId($eAsset['id'])->update(['createdAt' => '2026-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul

					$parts[$name] = $this->sellHalf($eAsset, '2026-06-15');

				}

				foreach([
					['serre', '2026-10-01', \ReloadLayerAction::class],
					['serre', '2026-06-16', \ReloadLayerAction::class],
					['serre', '2026-06-15', ['Asset::startDate.beforeSplit']],
					['serre', '2026-05-01', ['Asset::startDate.beforeSplit']],
					['serre', '2025-12-31', ['Asset::startDate.closedBalance']],
					['terrain', '2026-05-01', \ReloadLayerAction::class],
					['terrain', '2025-12-31', ['Asset::startDate.closedBalance']],
				] as [$name, $newStartDate, $expected]) {

					$before = $this->readStartDate($parts[$name])[0];

					$this->assertEquals($expected, $this->postStartDate($parts[$name], $newStartDate), $regime.$mode.$name.' au '.$newStartDate);
					$this->assertEquals(is_array($expected) ? $before : $newStartDate, $this->readStartDate($parts[$name])[0], $regime.$mode.$name.' au '.$newStartDate.', la fiche en base');

				}

			}

			$this->setMode($eFinancialYear, $accounting);

		}

	}

	/**
	 * Une fiche sortie sans dotation corrige encore ses dates, que sa plus-value lit. Celle d'acquisition ne quitte pas le
	 * premier bilan clos qui la porte : la part conservée, jugée sur elle, redeviendrait modifiable.
	 */
	public function testTheAcquisitionOfASoldAssetStaysOnItsClosedBalance(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = [
				'terrain' => self::LAND + self::NEW,
				'en service après la vente' => ['startDate' => '2027-02-01'] + self::NEW,
				'vendu deux fois' => self::LAND + self::NEW,
				'vendu en entier' => self::LAND + self::NEW,
				'au bilan de 2024 aussi' => ['acquisitionDate' => '2024-12-15'] + self::LAND + self::NEW,
				'acquis après l\'exercice' => ['acquisitionDate' => '2026-01-10'] + self::LAND + self::NEW,
			];

			foreach($assets as $name => $values) {
				$assets[$name] = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), $values);
				Asset::model()->whereId($assets[$name]['id'])->update(['createdAt' => '2025-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul
			}

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$parts = array_map(fn(Asset $eAsset) => $this->sellHalf($eAsset), array_diff_key($assets, ['vendu en entier' => TRUE]));
			$parts['vendu deux fois'] = $this->sellHalf($parts['vendu deux fois']);

			AssetLib::dispose(AssetLib::getById($assets['vendu en entier']['id']), ['disposalReason' => Asset::SALE, 'endedDate' => '2026-06-01', 'amountSold' => 100.0, 'vatRate' => '0'], simulate: FALSE);

			foreach([
				['terrain', '2026-01-05', '2025-12-31'],
				['terrain', '2025-12-31', NULL],
				['terrain', '2023-05-01', NULL],
				['en service après la vente', '2026-01-05', '2025-12-31'],
				['en service après la vente', '2025-06-01', NULL],
				['vendu deux fois', '2026-01-05', '2025-12-31'],
				['vendu en entier', '2026-01-05', '2025-12-31'],
				['vendu en entier', '2025-06-01', NULL],
				['au bilan de 2024 aussi', '2025-06-01', '2024-12-31'],
				['au bilan de 2024 aussi', '2024-06-01', NULL],
				['acquis après l\'exercice', '2026-02-05', NULL],
			] as [$name, $acquisitionDate, $endDate]) {

				$before = AssetLib::getById($assets[$name]['id'])['acquisitionDate'];
				$thrown = $this->postFiscal($assets[$name], $acquisitionDate);

				$this->assertEquals(($endDate === NULL) ? [] : ['Asset::acquisitionDate.closedBalance'], $this->getFails($thrown), $regime.$name.' au '.$acquisitionDate.' : '.$thrown::class);
				$this->assertEquals(($endDate === NULL) ? $acquisitionDate : $before, AssetLib::getById($assets[$name]['id'])['acquisitionDate'], $regime.$name.' au '.$acquisitionDate.', la fiche en base');

				if($endDate !== NULL) {
					$this->assertTrue(str_contains(json_encode($thrown->getFailWatch()->get(), JSON_UNESCAPED_UNICODE), $endDate), $regime.$name.', le bilan nommé');
				}

				$this->assertFrozen(['terrain', 'en service après la vente', 'vendu deux fois', 'au bilan de 2024 aussi'], $parts, $regime.$name.' au '.$acquisitionDate.', les parts, ');

			}

			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));

			$this->assertEquals([], $this->getFails($this->postFiscal($assets['en service après la vente'], '2026-01-05')), $regime.'2025 rouvert, la date se corrige');

		}

	}

	/** La page a jugé les dates, puis un exercice se clôt ou la vente change de jour avant l'écriture. */
	public function testAClosingDuringTheDatesOfASaleIsSeen(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), ['startDate' => '2027-02-01'] + self::NEW);
			Asset::model()->whereId($eAsset['id'])->update(['createdAt' => '2026-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul

			$eAssetKept = $this->sellHalf($eAsset, '2026-06-15');

			$eAssetRead = AssetLib::getById($eAsset['id']);
			$eAssetRead->build(['acquisitionDate'], ['acquisitionDate' => '2026-01-05']);

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$this->assertEquals(['Asset::update.frozen'], $this->getFails($this->catchFail(fn() => AssetLib::updateFiscal($eAssetRead, ['acquisitionDate']))), $regime.'2025 clos entre-temps');
			$this->assertEquals('2025-12-15', AssetLib::getById($eAsset['id'])['acquisitionDate'], $regime.'la date d\'acquisition en base');

			$eAssetRead = AssetLib::getById($eAssetKept['id']);
			$eAssetRead->build(['startDate'], ['startDate' => '2026-09-01']);

			Asset::model()->whereId($eAssetKept['id'])->update(['resumeDate' => '2026-10-01']);

			$this->assertEquals(['Asset::update.frozen'], $this->getFails($this->catchFail(fn() => AssetLib::updateStartDate($eAssetRead))), $regime.'la vente datée après la mise en service');
			$this->assertEquals('2027-02-01', $this->readStartDate($eAssetKept)[0], $regime.'la mise en service en base');

		}

	}

	private function postFiscal(Asset $eAsset, string $acquisitionDate): \Throwable {

		$eAsset = AssetLib::getById($eAsset['id']);

		return $this->replay('doUpdateFiscal', 'POST', [
			'id' => $eAsset['id'],
			'acquisitionDate' => $acquisitionDate,
			'startDate' => max($acquisitionDate, $eAsset['startDate']),
			'fiscalMode' => $eAsset['fiscalMode'],
			'fiscalDuration' => (string)$eAsset['fiscalDuration'],
			'fiscalDurationScale' => 'month',
		]);

	}

	private function getFails(?\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [];
	}

	private function catchFail(\Closure $write): ?\FailAction {

		try {
			$write();
		} catch(\FailAction $e) {
			return $e;
		}

		return NULL;

	}

	private function setMode(\financialYear\FinancialYear $eFinancialYear, array $values): void {

		\financialYear\FinancialYear::model()->update($eFinancialYear, $values);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Un terrain par nom, saisi pendant que 2025 est ouvert. */
	private function createLands(array $names): array {
		return array_map(fn() => AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), self::LAND), array_flip($names));
	}

	/** Rouvert puis refermé dans Ouvretaferme : l'exercice garde la date de sa première clôture. */
	private function reclose(): void {

		$closeDate = $this->findFinancialYearByYear('2025')['closeDate'];

		\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
		\financialYear\ClosingLib::reclose($this->findFinancialYearByYear('2025'));

		$this->assertEquals([TRUE, $closeDate], [$this->findFinancialYearByYear('2025')->isClosed(), $this->findFinancialYearByYear('2025')['closeDate']], 'la refermeture garde la date');

	}

	/** L'exercice 2025 comme avant toute clôture, sans fichier ni archive. */
	private function resetClosing(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2025');

		\financialYear\Import::model()->whereFinancialYear($eFinancialYear)->delete();
		\financialYear\Archive::model()->whereFinancialYear($eFinancialYear)->delete();
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Sans build() : la ligne d'un fichier traité, déposé clos, que la file écrit. */
	private function createImport(string $status = \financialYear\Import::DONE, string $financialYearStatus = \financialYear\Import::CLOSED, ?string $updatedAt = NULL): \financialYear\Import {

		$eImport = new \financialYear\Import([
			'financialYear' => $this->findFinancialYearByYear('2025'),
			'filename' => 'cloture.txt',
			'status' => $status,
			'financialYearStatus' => $financialYearStatus,
			'content' => '',
			'rules' => [],
			'updatedAt' => $updatedAt ?? new \Sql('NOW()'),
			'createdBy' => AssetFixtureTest::getUserByStructure($this->eStructure),
		]);

		\financialYear\Import::model()->insert($eImport);

		return $eImport;

	}

	/** La fin du traitement du dernier fichier, sans ses écritures : l'exercice du décor porte les siennes. */
	private function closeByImport(array $imports): void {

		$eFinancialYear = $this->findFinancialYearByYear('2025');

		if($this->assertDecorPresent(\journal\TrialBalanceLib::isBalanced($eFinancialYear), 'l\'exercice 2025 est équilibré, sans quoi l\'import le laisse ouvert') === FALSE) {
			return;
		}

		new \ReflectionMethod(\financialYear\ImportLib::class, 'updateFinancialYearStatus')->invoke(NULL, array_last($imports), $eFinancialYear);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue($this->findFinancialYearByYear('2025')->isClosed(), 'l\'import clôt l\'exercice');

	}

	/** Le moment de la saisie, que le schéma pose seul, compté depuis le jour de la clôture et l'heure de son archive. */
	private function setCreatedAt(array $assets): void {

		$closeDate = $this->findFinancialYearByYear('2025')['closeDate'];

		foreach($assets as $name => $eAsset) {
			Asset::model()->whereId($eAsset['id'])->update(['createdAt' => match($name) {
				'la veille' => date('Y-m-d 18:00:00', strtotime($closeDate.' -1 day')),
				'avant le fichier' => $closeDate.' 00:00:00',
				'après le fichier' => $closeDate.' 23:59:59',
				'le lendemain' => date('Y-m-d 09:00:00', strtotime($closeDate.' +1 day')),
			}]);
		}

	}

	/** Le livre des recettes n'arrête pas de bilan : aucune clôture n'y fige une fiche. */
	public function testEachRegimeButTheBookFreezesTheLand(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
			$label = $this->setTenue($accountingMode, $hasVat, $isCashReceipts ? \financialYear\FinancialYear::CASH : \financialYear\FinancialYear::ACCRUAL);

			$assets = $this->createLands(['terrain', 'part conservée']);

			foreach($assets as $eAsset) {
				Asset::model()->whereId($eAsset['id'])->update(['createdAt' => '2026-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul
			}

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$assets['part conservée'] = $this->sellHalf($assets['part conservée']);

			$this->assertFrozen($isCashReceipts ? [] : array_keys($assets), $assets, $label);

		});

	}

	/** L'écran et l'API refusent, sans rien écrire. La description, seule, se modifie encore à l'écran. */
	public function testTheRoutesRefuse(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = array_intersect_key($this->createAssets(), array_flip(['terrain', 'bien amorti', 'subvention', 'en service après la clôture', 'créé après la clôture']));

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			foreach($assets as $name => $eAsset) {

				$label = $regime.$name;
				$isFrozen = in_array($name, self::FROZEN);
				$properties = AssetLib::getPropertiesUpdate('api');

				$update = $this->replay('update', 'GET', ['id' => $eAsset['id']]);
				$this->assertEquals($isFrozen ? \NotExpectedAction::class : \ViewAction::class, $update::class, $label.', le formulaire : '.$this->describeThrown($update));

				$response = $this->callApi('PUT', 'asset/{id}', ['properties' => ['description'], 'description' => 'Par l\'API'], ['id' => $eAsset['id']]);
				$this->assertEquals($isFrozen ? [412, 'accept_update_all'] : [200, NULL], [$response['status'], $response['body'][0]['code'] ?? NULL], $label.', l\'API : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

				$doUpdate = $this->replay('doUpdate', 'POST', ['id' => $eAsset['id'], 'value' => 15000.0, 'economicDurationScale' => 'month', 'fiscalDurationScale' => 'month'] + $eAsset->extracts($properties));
				$this->assertEquals($isFrozen ? \NotExpectedAction::class : \ReloadAction::class, $doUpdate::class, $label.', l\'envoi : '.$this->describeThrown($doUpdate));
				$this->assertEquals($isFrozen ? [(float)$eAsset['value'], $name] : [15000.0, $name], array_values(AssetLib::getById($eAsset['id'])->extracts(['value', 'description'])), $label.', la fiche en base');

				$quick = $this->replay('/@module/asset/Asset/doQuick', 'POST', ['id' => $eAsset['id'], 'property' => 'description', 'description' => 'Décrit']);
				$this->assertEquals('Décrit', AssetLib::getById($eAsset['id'])['description'], $label.', la description : '.$this->describeThrown($quick));

				$delete = $this->replay('doDelete', 'POST', ['id' => $eAsset['id']]);
				$this->assertEquals($isFrozen, AssetLib::getById($eAsset['id'])->notEmpty(), $label.', la suppression : '.$this->describeThrown($delete));

			}

		}

	}

	/** L'exercice clos entre l'ouverture du formulaire et son envoi : la fiche se rejuge sous verrou, sur ce qui est en base. */
	public function testAClosingDuringTheEditIsSeen(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createAssets();

			foreach(['terrain', 'bien amorti'] as $name) {

				$this->setClosing(\financialYear\FinancialYear::OPEN);

				$eAsset = AssetLib::getById($assets[$name]['id']);

				$this->assertTrue($eAsset->acceptUpdateAll(), $regime.$name.', ouverte au formulaire');

				$eAsset->build(['value'], ['value' => 15000.0]);

				$this->setClosing(\financialYear\FinancialYear::CLOSE);

				$codes = [];

				try {
					AssetLib::updateAll($eAsset, ['value']);
				} catch(\FailAction $e) {
					$codes = array_column($e->getFailWatch()->get(), 1);
				}

				$this->assertEquals([['Asset::update.frozen'], (float)$assets[$name]['value']], [$codes, AssetLib::getById($eAsset['id'])['value']], $regime.$name);

			}

		}

	}

	/** « Modifier » reste au menu et dit le geste qui reste : rouvrir le seul exercice qui fige la fiche, sinon l'écriture qu'elle accepte. */
	public function testTheMenuTellsTheGestureLeft(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createAssets();
			$link = '/asset/:update';

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			foreach([TRUE, FALSE] as $isReopenable) {

				$this->setReopenable($isReopenable);

				foreach([
					'terrain' => [self::MENU_REOPEN, self::MENU_LAND],
					'bien amorti' => [self::MENU_REOPEN, self::MENU_AMORTIZED],
					'subvention' => [self::MENU_GRANT_REOPEN, self::MENU_GRANT],
					'subvention sans plan' => [self::MENU_GRANT_REOPEN, self::MENU_GRANT],
					'dotation manquante' => [self::MENU_REOPEN, self::MENU_AMORTIZED],
					'en service après la clôture' => [self::MENU_START_REOPEN, self::MENU_START_CLOSED],
					'créé après la clôture' => NULL,
				] as $name => $expected) {

					$label = $regime.$name.($isReopenable ? ', 2025 rouvrable' : ', 2025 non rouvrable');
					$menu = $this->getMenu($assets[$name]);

					$this->assertEquals(($expected === NULL) ? [] : [$expected[$isReopenable ? 0 : 1]], $this->getAlerts($menu), $label.', le message');
					$this->assertEquals($expected === NULL, str_contains($menu, $link), $label.', le formulaire');

				}

			}

			$this->assertTrue(AssetLib::getById($assets['terrain']['id'])->acceptAttach(), $regime.'terrain, le rattachement annoncé est ouvert');

			// Une dotation reste après la réouverture : le menu n'a alors rien à annoncer
			$eAmortization = new Amortization(['asset' => $assets['bien amorti'], 'amount' => 1.0, 'type' => Amortization::ECONOMIC, 'date' => '2025-12-31', 'financialYear' => $this->findFinancialYearByYear('2025')]);
			Amortization::model()->insert($eAmortization); // Sans build() : la ligne qu'une clôture écrit

			$this->assertEquals([FALSE, FALSE], array_map(fn(string $text) => str_contains($this->getMenu($assets['bien amorti']), $text), ['data-alert', $link]), $regime.'un bien doté');

		}

	}

	/** Le champ rapide de la mise en service, posté avec une valeur qu'il ne doit pas écrire : les refus, ou l'action rendue. */
	private function postStartDate(Asset $eAsset, string $startDate): array|string {

		$thrown = $this->replay('/@module/asset/Asset/doQuick', 'POST', ['id' => $eAsset['id'], 'property' => 'startDate', 'startDate' => $startDate, 'value' => 1.0]);

		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $thrown::class;

	}

	private function readStartDate(Asset $eAsset): array {
		return array_values(AssetLib::getById($eAsset['id'])->extracts(['startDate', 'endDate', 'value', 'acquisitionDate']));
	}

	/**
	 * Un bien de 3 600 € sur cinq ans, acheté le 15 décembre 2025 : en service en mai 2026, il dote 480 € en 2026, en
	 * septembre 240 €. L'ancienne date et la nouvelle tombent après l'exercice clos, sans quoi une dotation y manque.
	 */
	public function testTheStartDateOfAFrozenAssetIsCorrected(): void {

		foreach($this->eachAccounting() as $regime) {

			$assets = $this->createAssets();
			$names = ['en service après la clôture', 'subvention sans reprise'];

			$this->assertEquals(\NotExpectedAction::class, $this->postStartDate($assets['en service après la clôture'], '2026-09-01'), $regime.'libre, la fiche se modifie par son formulaire');

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			foreach($assets as $name => $eAsset) {
				if($eAsset->isInProgress() === FALSE) {
					$this->assertEquals(in_array($name, $names), $this->isStartDateOffered($eAsset), $regime.$name.', le champ proposé');
				}
			}

			foreach($names as $name) {

				$label = $regime.$name;
				$eAsset = $assets[$name];

				$this->assertEquals(\ReloadLayerAction::class, $this->postStartDate($eAsset, '2026-09-01'), $label.', de mai à septembre');
				$this->assertEquals(['2026-09-01', '2031-08-31', 3600.0, '2025-12-15'], $this->readStartDate($eAsset), $label.', la fin du plan suit, rien d\'autre ne change');

				if($name === 'en service après la clôture') {
					$this->assertEquals(240.0, AmortizationLib::computeTable(AssetLib::getById($eAsset['id']))[0]['amortizationValue'], $label.', la dotation de 2026');
				}

				foreach(['2025-10-01' => 'octobre 2025', '2025-12-31' => 'le dernier jour de l\'exercice clos'] as $date => $day) {
					$this->assertEquals(['Asset::startDate.closedBalance'], $this->postStartDate($eAsset, $date), $label.', '.$day);
				}

				$this->assertEquals('2026-09-01', $this->readStartDate($eAsset)[0], $label.', refusée, la date reste');
				$this->assertEquals(\ReloadLayerAction::class, $this->postStartDate($eAsset, '2026-01-01'), $label.', le lendemain de l\'exercice clos');

			}

			foreach(['dotation manquante', 'en service le dernier jour', 'bien amorti', 'terrain'] as $name) {

				$before = $this->readStartDate($assets[$name]);

				$this->assertEquals(\NotExpectedAction::class, $this->postStartDate($assets[$name], '2026-05-01'), $regime.$name.', l\'ancienne date n\'est pas après l\'exercice clos');
				$this->assertEquals($before, $this->readStartDate($assets[$name]), $regime.$name.', rien n\'est écrit');

			}

			$eAsset = $assets['en service après la clôture'];

			$response = $this->callApi('PUT', 'asset/{id}', ['properties' => ['acquisitionDate', 'economicMode', 'fiscalMode', 'startDate'], 'startDate' => '2026-09-01'] + $eAsset->extracts(['acquisitionDate', 'economicMode', 'fiscalMode']), ['id' => $eAsset['id']]);
			$this->assertEquals([412, 'accept_update_all'], [$response['status'], $response['body'][0]['code'] ?? NULL], $regime.'l\'API refuse aussi cette date');
			\user\ConnectionLib::setOnline(AssetFixtureTest::getUserByStructure($this->eStructure)); // L'appel d'API déconnecte la personne en ligne

			$eAmortization = new Amortization(['asset' => $eAsset, 'amount' => 1.0, 'type' => Amortization::ECONOMIC, 'date' => '2026-12-31', 'financialYear' => $this->findFinancialYearByYear('2026')]);
			Amortization::model()->insert($eAmortization); // Sans build() : la ligne qu'une clôture écrit

			$this->assertEquals([FALSE, \NotExpectedAction::class], [$this->isStartDateOffered($eAsset), $this->postStartDate($eAsset, '2026-09-01')], $regime.'une fiche dotée');

			Asset::model()->update($assets['subvention sans reprise'], ['status' => Asset::SOLD]);
			$this->assertEquals(\NotExpectedAction::class, $this->postStartDate($assets['subvention sans reprise'], '2026-09-01'), $regime.'une fiche sortie');

		}

	}

	/** Deux exercices clos : c'est le dernier qui borne la mise en service. */
	public function testTheLastClosedYearBoundsTheStartDate(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), ['acquisitionDate' => '2024-12-15'] + self::NEW);

			Asset::model()->whereId($eAsset['id'])->update(['createdAt' => '2025-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul

			$this->assertEquals(\ReloadLayerAction::class, $this->postStartDate($eAsset, '2025-06-01'), $regime.'2024 seul clos');

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$this->assertEquals(['2024-12-31', '2025-12-31'], $eAsset->getClosedBalanceFinancialYears()->sort(['endDate' => SORT_ASC])->getColumn('endDate'), $regime.'les deux exercices figent la fiche');
			$this->assertEquals(\NotExpectedAction::class, $this->postStartDate($eAsset, '2026-05-01'), $regime.'en service pendant le dernier');

			Asset::model()->update($eAsset, ['startDate' => '2026-05-01']);

			$this->assertEquals(['Asset::startDate.closedBalance'], $this->postStartDate($eAsset, '2025-06-01'), $regime.'après le premier, pendant le dernier');

		}

	}

	/**
	 * Un bien de 3 600 € sur cinq ans, en service le 1er octobre 2025, à qui manquent les 180 € de 2025 : rouvrir libère la
	 * fiche, refermer ne dote rien. La dotation est celle que l'exploitant écrit pendant la réouverture.
	 */
	public function testRecloseBooksNoMissingAmortization(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = $this->createAssets()['dotation manquante'];

			$read = fn(): array => [
				AssetLib::getById($eAsset['id'])->acceptUpdateAll(),
				Amortization::model()->whereAsset($eAsset)->count(),
				\journal\Operation::model()->select(['type', 'amount'])->whereFinancialYear($this->findFinancialYearByYear('2025'))->whereAccountLabel('28154000')->getCollection()->makeArray(fn($eOperation) => [$eOperation['type'], $eOperation['amount']]),
			];

			$this->setClosing(\financialYear\FinancialYear::CLOSE);
			$this->assertEquals([FALSE, 0, []], $read(), $regime.'clos, la fiche est figée et rien n\'est doté');

			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
			$this->assertEquals([TRUE, 0, []], $read(), $regime.'rouvert, la fiche est libre');

			\financialYear\ClosingLib::reclose($this->findFinancialYearByYear('2025'));
			$this->assertEquals([FALSE, 0, []], $read(), $regime.'refermé sans rien écrire, rien n\'est doté');

			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));

			$hash = $this->writeAmortization('28154000');

			foreach(['refermé', 'rouvert et refermé encore'] as $state) {

				if($this->findFinancialYearByYear('2025')->isClosed()) {
					\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
				}

				\financialYear\ClosingLib::reclose($this->findFinancialYearByYear('2025'));

				$this->assertEquals([FALSE, 0, [[\journal\Operation::CREDIT, 180.0]]], $read(), $regime.$state.', les 180 € écrits à la main, une fois, que la fiche ne porte pas');

			}

			\journal\Operation::model()->whereHash($hash)->delete(); // Le régime suivant repart d'un exercice sans dotation

		}

	}

	/**
	 * Le même bien, 180 € écrits à la main dans 2025 rouvert, puis les clôtures de 2026 à 2030 : le compte 28 reçoit 3 600 €,
	 * la valeur du bien. La fiche n'en porte que 3 420, l'écriture à la main ne lui étant pas rattachée.
	 */
	public function testAHandwrittenAmortizationIsNotBookedAgain(): void {

		foreach($this->eachAccounting() as $position => $regime) {

			$eAsset = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), ['acquisitionDate' => '2025-10-01', 'startDate' => '2025-10-01', 'accountLabel' => '215490'.$position.'0'] + self::NEW);

			$this->setClosing(\financialYear\FinancialYear::CLOSE);
			\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
			$this->writeAmortization('2815490'.$position);
			\financialYear\ClosingLib::reclose($this->findFinancialYearByYear('2025'));

			$this->addYears();

			foreach(['2026', '2027', '2028', '2029', '2030'] as $year) {
				AssetLib::amortizeAll($this->findFinancialYearByYear($year));
			}

			$read = fn(\Collection $c): array => $c->makeArray(fn($e) => mb_substr($e['date'], 0, 4).' : '.$e['amount']);
			$booked = ['2026 : 720', '2027 : 720', '2028 : 720', '2029 : 720', '2030 : 540'];

			$this->assertEquals($booked, $read(Amortization::model()->select(['amount', 'date'])->whereAsset($eAsset)->whereType(Amortization::ECONOMIC)->sort('date')->getCollection()), $regime.'les dotations de la fiche');
			$this->assertEquals(['2025 : 180', ...$booked], $read(\journal\Operation::model()->select(['amount', 'date'])->whereAccountLabel('2815490'.$position)->whereType(\journal\Operation::CREDIT)->sort('date')->getCollection()), $regime.'le crédit du 28');

		}

	}

	/** Une dotation de 180 € que l'exploitant écrit au dernier jour de 2025. Rend le groupe des deux lignes. */
	private function writeAmortization(string $amortizationLabel): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach(['68112215' => \journal\Operation::DEBIT, $amortizationLabel => \journal\Operation::CREDIT] as $accountLabel => $type) {
			\journal\OperationLib::createFromValues([
				'financialYear' => $this->findFinancialYearByYear('2025')['id'],
				'date' => '2025-12-31',
				'accountNumber' => mb_substr((string)$accountLabel, 0, 4),
				'accountLabel' => (string)$accountLabel,
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
				'hash' => $hash,
				'description' => 'Dotation de 2025',
				'type' => $type,
				'amount' => 180.0,
			]);
		}

		return $hash;

	}

	/** Les exercices qui manquent jusqu'à la fin du plan, avec leur plan de comptes, sans ce que leur ouverture écrit d'autre. */
	private function addYears(): void {

		$eFinancialYearModel = $this->findFinancialYearByYear('2026');

		foreach(['2027', '2028', '2029', '2030'] as $year) {

			if(\financialYear\FinancialYear::model()->whereStartDate($year.'-01-01')->exists()) {
				continue;
			}

			$eFinancialYear = \financialYear\FinancialYear::model()
				->select(\financialYear\FinancialYear::model()->getProperties())
				->whereId($eFinancialYearModel['id'])
				->get();

			unset($eFinancialYear['id']);
			$eFinancialYear['startDate'] = $year.'-01-01';
			$eFinancialYear['endDate'] = $year.'-12-31';

			\financialYear\FinancialYear::model()->insert($eFinancialYear);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);
			\account\AccountLib::duplicateForFinancialYear($eFinancialYear);

		}

	}

	/** L'exercice clos, ou la dotation écrite, entre l'ouverture du champ et son envoi : la fiche se rejuge sous verrou. */
	public function testAClosingDuringTheStartDateEditIsSeen(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = $this->createAssets()['en service après la clôture'];

			$this->setClosing(\financialYear\FinancialYear::CLOSE);

			$close = function() {
				\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-03-01']);
				\financialYear\FinancialYearLib::deleteCache($this->eStructure);
			};

			foreach([
				'la dotation est écrite' => ['2026-05-01', function() use($eAsset) {
					$eAmortization = new Amortization(['asset' => $eAsset, 'amount' => 1.0, 'type' => Amortization::ECONOMIC, 'date' => '2026-12-31', 'financialYear' => $this->findFinancialYearByYear('2026')]);
					Amortization::model()->insert($eAmortization); // Sans build() : la ligne qu'une clôture écrit
				}],
				'2026 est clos' => ['2026-05-01', $close],
				'2026 est clos, seule la nouvelle date y tombe' => ['2027-05-01', $close],
			] as $name => [$startDate, $change]) {

				Asset::model()->whereId($eAsset['id'])->update(['startDate' => $startDate]);

				$eAssetRead = AssetLib::getById($eAsset['id']);
				$eAssetRead->build(['startDate'], ['startDate' => '2026-09-01']);

				$change();

				$codes = [];

				try {
					AssetLib::updateStartDate($eAssetRead);
				} catch(\FailAction $e) {
					$codes = array_column($e->getFailWatch()->get(), 1);
				}

				$this->assertEquals([['Asset::update.frozen'], $startDate], [$codes, $this->readStartDate($eAsset)[0]], $regime.$name);

				Amortization::model()->whereAsset($eAsset)->delete();
				\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			}

		}

	}

	/** Le champ rapide de la mise en service, sur ce que la page de la fiche prépare. */
	private function isStartDateOffered(Asset $eAsset): bool {

		$thrown = $this->replay('/immobilisation/{id}', 'GET', ['id' => $eAsset['id']]);

		$this->assertEquals(\ViewAction::class, $thrown::class, 'la fiche s\'affiche : '.$this->describeThrown($thrown));

		$h = AssetUi::getSummary(\structure\Structure::getConnected(), $this->getElementReplayed());

		$this->assertTrue(str_contains($h, 'post-property="description"') or $eAsset['status'] !== Asset::ONGOING, 'témoin, le champ du libellé est là');

		return str_contains($h, 'post-property="startDate"');

	}

	/** L'exercice 2025 clos se rouvre tant que 2026 n'a pas de bilan d'ouverture. Sans 2027 : deux exercices ouverts empêchent d'en rouvrir un. */
	private function setReopenable(bool $isReopenable): void {

		\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->delete();
		\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['openDate' => $isReopenable ? NULL : '2026-01-02']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertDecorPresent($this->findFinancialYearByYear('2025')->acceptReOpen() === $isReopenable, 'l\'exercice 2025 se rouvre, ou non, comme le cas le veut');

	}

	/** Les messages que le menu affiche à la place d'un formulaire. */
	private function getAlerts(string $menu): array {

		preg_match_all('/<a data-alert="([^"]*)"/', $menu, $alerts);

		return $alerts[1];

	}

	/** Le menu de la fiche, sur ce que sa page prépare. */
	private function getMenu(Asset $eAsset): string {

		$thrown = $this->replay('/immobilisation/{id}', 'GET', ['id' => $eAsset['id']]);

		$this->assertEquals(\ViewAction::class, $thrown::class, 'la fiche s\'affiche : '.$this->describeThrown($thrown));

		return new AssetUi()->getUpdate($this->getElementReplayed());

	}

}
?>
