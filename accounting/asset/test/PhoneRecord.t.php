<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');
require_once(LIME_DIRECTORY.'/main/main/test/PhoneFixture.php');

/**
 * La fiche d'une immobilisation : ses caractéristiques, face au résumé des panneaux de cession, les montants qu'elle prend
 * au registre de l'exercice, et ses gestes, que des disques portent à la place d'un menu.
 *
 * Structure F1 du décor : 2025 clos, 2026 ouvert, un membre qui consulte sans écrire.
 *
 * Lancement : dev/test package=asset file=PhoneRecord
 */
class PhoneRecordTest extends AssetFixtureTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	const EMAIL_OBSERVER = 'decor.f1.observateur@example.org';

	const LAND = ['accountNumber' => '211', 'accountLabel' => '21100000', 'value' => 60000.0, 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL];
	const RESUMED = ['value' => 10000.0, 'acquisitionDate' => '2022-01-01', 'startDate' => '2022-01-01', 'fiscalMode' => Asset::DEGRESSIVE, 'resumeDate' => '2026-01-01'];
	const GRANT = ['accountNumber' => '131', 'accountLabel' => '13100000', 'value' => 6000.0];

	/** La structure du dernier rejeu, qui porte l'exercice affiché : la vue la reçoit de la page. */
	private \structure\Structure $eStructureReplayed;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-06-15 12:00:00');

		\user\ConnectionLib::setOnline($this->getUser());

	}

	/**
	 * La ligne que la page lit pour une fiche seule est celle du registre, montant par montant, le nom du compte excepté, que
	 * la page lit elle-même. Le livre des recettes n'en a pas.
	 */
	public function testTheRowOfARecordIsTheOneOfTheRegister(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->tearDown();
			$this->setUp();

			$eFinancialYear = $this->findFinancialYearByYear('2026');
			$assets = $this->createAssets($eFinancialYear);

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			foreach([\financialYear\FinancialYear::BA_REEL_SIMPLIFIE, \financialYear\FinancialYear::MICRO_BA] as $taxSystem) {

				if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $taxSystem !== \financialYear\FinancialYear::MICRO_BA) {
					continue;
				}

				// Sans build() : l'écran refuse de changer le régime d'un exercice qui porte des écritures, et le cas ne lit que son effet sur le registre
				\financialYear\FinancialYear::model()->update($eFinancialYear, ['taxSystem' => $taxSystem, 'incomeTax' => NULL]);
				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

				$label = $accountingMode.', '.$taxSystem.', '.($hasVat ? 'assujettie' : 'non assujettie').' : ';

				$rows = [];

				foreach(['asset', 'grant'] as $type) {
					foreach(AmortizationLib::getByFinancialYear($this->findFinancialYearByYear('2026'), $type) as $row) {
						$rows[$row['id']] = $row;
					}
				}

				foreach($assets as $name => $eAsset) {

					$register = $this->replayAsset($eAsset)['register'];

					if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS or in_array($name, ['en cours', 'après l\'exercice'])) {
						$this->assertEquals([], $register, $label.$name.', aucune ligne');
						continue;
					}

					if($this->assertDecorPresent(isset($rows[$eAsset['id']]), $label.$name.' est au registre') === FALSE) {
						continue;
					}

					$this->assertEquals([], $this->diffRows(['accountDescription' => NULL] + $rows[$eAsset['id']], $register), $label.$name.', le registre puis la fiche');

				}

			}

		});

	}

	/** Les montants du registre sur la fiche, écrits à la main : les nuls n'y sont pas, et un montant repris garde son nom. */
	public function testTheAmountsOfTheRegisterAreOnTheRecord(): void {

		$assets = $this->createAssets($this->findFinancialYearByYear('2026'));

		// Repris au 01/01/2026 après quatre ans : 8 000 en comptabilité et 626,88 de dérogatoire, que 2026 reprend en entier, et plus de valeur à sa fin
		$this->assertEquals([
			'Valeur au début' => '10 000,00 €',
			'Cumul antérieur' => '8 000,00 €',
			"Dotation de l'exercice" => '2 000,00 €',
			'Cumul fin' => '10 000,00 €',
			'Valeur nette comptable au 31/12/2026' => '0,00 €',
			'Dérogatoires, cumul antérieur' => '626,88 €',
			'Dérogatoires, reprise' => '626,88 €',
			'Valeur nette fiscale au 31/12/2026' => '0,00 €',
		], $this->readAmounts($assets['semoir']));

		// 60 000 dont 1 500 dépréciés dans l'exercice
		$this->assertEquals([
			'Acquisition ou apport' => '60 000,00 €',
			'Dépréciations, dotation' => '1 500,00 €',
			'Dépréciations, cumul fin' => '1 500,00 €',
			'Valeur nette comptable au 31/12/2026' => '58 500,00 €',
			'Valeur nette fiscale au 31/12/2026' => '58 500,00 €',
		], $this->readAmounts($assets['terrain']));

		// 1 200 cédés sur 4 800, après cinq mois : l'exercice de la sortie ne compte que la part cédée
		$this->assertEquals([
			'Acquisition ou apport' => '1 200,00 €',
			"Dotation de l'exercice" => '100,00 €',
			'Cumul fin' => '100,00 €',
			'Diminution de valeur brute' => '1 200,00 €',
		], $this->readAmounts($assets['vendu en partie']));

		$this->assertEquals([], $this->readAmounts($assets['en cours']), 'une immobilisation en cours n\'est pas au registre');
		$this->assertEquals([], $this->readAmounts($assets['après l\'exercice']), 'ni un bien acquis après l\'exercice');

	}

	/** Un montant négatif reste sur la fiche, avec son signe : seuls les nuls en sortent. */
	public function testANegativeAmountStaysOnTheRecord(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$eAsset = self::asset($eFinancialYear, self::LAND);

		// Sans build() : la saisie refuse une reprise sans dépréciation, qui laisse ici un cumul négatif
		DepreciationLib::create(new Depreciation([
			'asset' => $eAsset,
			'financialYear' => $eFinancialYear,
			'amount' => 400.0,
			'way' => Depreciation::RECOVERY,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		]));

		$this->assertEquals([
			'Acquisition ou apport' => '60 000,00 €',
			'Dépréciations, reprise' => '400,00 €',
			'Dépréciations, cumul fin' => '-400,00 €',
			'Valeur nette comptable au 31/12/2026' => '60 400,00 €',
			'Valeur nette fiscale au 31/12/2026' => '60 400,00 €',
		], $this->readAmounts($eAsset));

	}

	/** 60 000 dépréciés de 1 500 en 2025, et 10 000 au dégressif acquis le 01/01/2026 : 3 500 au fiscal, 2 000 en comptabilité, 1 500 de dérogatoire encore ouvert. */
	public function testTheCumulativeAmountsKeepTheirName(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		$eAssetDepreciated = self::asset($eFinancialYear, ['acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01'] + self::LAND, enteredBeforeResumeRule: TRUE);

		$eFinancialYearClosed = $this->findFinancialYearByYear('2025');

		// Sans build() : le formulaire borne le montant par la valeur à la clôture, que le décor ne pose pas
		self::beforeClosing($eFinancialYearClosed, fn() => DepreciationLib::create(new Depreciation([
			'asset' => $eAssetDepreciated,
			'financialYear' => $eFinancialYearClosed,
			'amount' => 1500.0,
			'way' => Depreciation::DOTATION,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		])));

		$this->assertEquals([
			'Valeur au début' => '60 000,00 €',
			'Dépréciations, cumul antérieur' => '1 500,00 €',
			'Dépréciations, cumul fin' => '1 500,00 €',
			'Valeur nette comptable au 31/12/2026' => '58 500,00 €',
			'Valeur nette fiscale au 31/12/2026' => '58 500,00 €',
		], $this->readAmounts($eAssetDepreciated));

		$this->assertEquals([
			'Acquisition ou apport' => '10 000,00 €',
			"Dotation de l'exercice" => '2 000,00 €',
			'Cumul fin' => '2 000,00 €',
			'Valeur nette comptable au 31/12/2026' => '8 000,00 €',
			'Dérogatoires, dotation' => '1 500,00 €',
			'Dérogatoires, cumul fin' => '1 500,00 €',
			'Valeur nette fiscale au 31/12/2026' => '6 500,00 €',
		], $this->readAmounts(self::asset($eFinancialYear, ['value' => 10000.0, 'fiscalMode' => Asset::DEGRESSIVE])));

	}

	/**
	 * 1 200 sur cinq ans depuis 2025, dont 2025 seul est doté : 960 à la fin de 2025, 720 à la fin de 2026. La comptable de la fiche
	 * porte la date de 2025, et 2025 affiché ne la répète pas.
	 */
	public function testTheNetValuesOfTheExerciseShareTheirDate(): void {

		$eAsset = self::asset($this->findFinancialYearByYear('2026'), ['value' => 1200.0, 'acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01'], enteredBeforeResumeRule: TRUE);
		$this->amortize($eAsset, $this->findFinancialYearByYear('2025'), 240.0);

		$this->assertEquals('960,00 €', $this->readValue($eAsset, 'Valeur nette comptable au 31/12/2025'), 'la fiche');
		$this->assertEquals([
			'Valeur au début' => '1 200,00 €',
			'Cumul antérieur' => '240,00 €',
			"Dotation de l'exercice" => '240,00 €',
			'Cumul fin' => '480,00 €',
			'Valeur nette comptable au 31/12/2026' => '720,00 €',
			'Valeur nette fiscale au 31/12/2026' => '720,00 €',
		], $this->readAmounts($eAsset));
		$this->assertEquals("Registre de l'exercice 2026", $this->readTitle($eAsset));

		$this->assertEquals([
			'Acquisition ou apport' => '1 200,00 €',
			"Dotation de l'exercice" => '240,00 €',
			'Cumul fin' => '240,00 €',
			'Valeur nette comptable au 31/12/2025' => '960,00 €',
			'Valeur nette fiscale au 31/12/2025' => '960,00 €',
		], $this->readAmounts($eAsset, '2025'));
		$this->assertEquals(NULL, $this->readValue($eAsset, 'Valeur nette comptable au 31/12/2025', '2025'), 'une seule fois sur la fiche');
		$this->assertEquals("Registre de l'exercice 2025", $this->readTitle($eAsset, '2025'));

	}

	/** Un bien encore détenu dit qu'il ne vaut plus rien : 1 200 sur 24 mois depuis 2025, puis sur 12 mois en comptabilité et 60 au fiscal, où seule la comptable est nulle. */
	public function testAnAssetStillHeldSaysItsNullValues(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		$eAsset = self::asset($eFinancialYear, ['value' => 1200.0, 'acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01', 'economicDuration' => 24, 'fiscalDuration' => 24], enteredBeforeResumeRule: TRUE);
		$this->amortize($eAsset, $this->findFinancialYearByYear('2025'), 600.0);

		$this->assertEquals('600,00 €', $this->readValue($eAsset, 'Valeur nette comptable au 31/12/2025'), 'la fiche');
		$this->assertEquals([
			'Valeur au début' => '1 200,00 €',
			'Cumul antérieur' => '600,00 €',
			"Dotation de l'exercice" => '600,00 €',
			'Cumul fin' => '1 200,00 €',
			'Valeur nette comptable au 31/12/2026' => '0,00 €',
			'Valeur nette fiscale au 31/12/2026' => '0,00 €',
		], $this->readAmounts($eAsset));

		$this->assertEquals([
			'Acquisition ou apport' => '1 200,00 €',
			"Dotation de l'exercice" => '1 200,00 €',
			'Cumul fin' => '1 200,00 €',
			'Valeur nette comptable au 31/12/2026' => '0,00 €',
			'Valeur nette fiscale au 31/12/2026' => '960,00 €',
		], $this->readAmounts(self::asset($eFinancialYear, ['value' => 1200.0, 'economicDuration' => 12])));

	}

	/**
	 * Vendu le 31/05/2026, un bien n'a plus de valeur à la fin de 2026, et 2025 dit celles d'avant la vente : 1 200 sur cinq ans
	 * depuis 2025, puis sur douze mois, sans dotation dans l'année de la vente.
	 */
	public function testASoldAssetSaysItsValuesBeforeTheSaleOnly(): void {

		foreach([[60, 240.0, '240,00 €', ["Dotation de l'exercice" => '100,00 €', 'Cumul fin' => '340,00 €'], '860,00 €', '960,00 €'], [12, 1200.0, '1 200,00 €', ['Cumul fin' => '1 200,00 €'], '0,00 €', '0,00 €']] as [$duration, $amount, $before, $year, $valueSale, $value]) {

			$eAsset = self::asset($this->findFinancialYearByYear('2026'), ['value' => 1200.0, 'acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01', 'economicDuration' => $duration, 'fiscalDuration' => $duration], enteredBeforeResumeRule: TRUE);
			$this->amortize($eAsset, $this->findFinancialYearByYear('2025'), $amount);

			AssetLib::dispose(AssetLib::getById($eAsset['id']), ['disposalReason' => Asset::SALE, 'endedDate' => '2026-05-31', 'amountSold' => 1000.0], simulate: FALSE);

			$this->assertEquals($valueSale, $this->readValue($eAsset, 'Valeur nette comptable au 31/05/2026'), 'la fiche, '.$duration.' mois');
			$this->assertEquals(['Valeur au début' => '1 200,00 €', 'Cumul antérieur' => $before] + $year + ['Diminution de valeur brute' => '1 200,00 €'], $this->readAmounts($eAsset), 'l\'exercice de la vente, '.$duration.' mois');
			$this->assertEquals([
				'Acquisition ou apport' => '1 200,00 €',
				"Dotation de l'exercice" => $before,
				'Cumul fin' => $before,
				'Valeur nette comptable au 31/12/2025' => $value,
				'Valeur nette fiscale au 31/12/2025' => $value,
			], $this->readAmounts($eAsset, '2025'), 'l\'exercice d\'avant, '.$duration.' mois');

		}

	}

	/** Les valeurs nettes sont celles de la fin de l'exercice, décalé ou de plus de douze mois. */
	public function testTheDateIsTheEndOfTheExercise(): void {

		foreach([
			['2026-01-01', '2026-12-31', '2026', '31/12/2026', 'Acquisition ou apport', '240,00 €', '960,00 €'],
			['2026-01-01', '2027-06-30', '2026 - 2027', '30/06/2027', 'Acquisition ou apport', '360,00 €', '840,00 €'],
			['2026-07-01', '2027-06-30', '2026 - 2027', '30/06/2027', 'Acquisition ou apport', '240,00 €', '960,00 €'],
		] as [$startDate, $endDate, $year, $date, $entry, $dotation, $value]) {

			$this->tearDown();
			$this->setUp();
			$this->setClock('2026-09-15 12:00:00');

			$eFinancialYear = $this->findFinancialYearByYear('2026');

			// Sans build() : l'écran refuse de changer les dates d'un exercice qui porte des écritures, et le cas ne lit que son effet sur la fiche
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['startDate' => $startDate, 'endDate' => $endDate]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$eAsset = self::asset($this->findFinancialYearByYear('2026'), ['value' => 1200.0]);

			$this->assertEquals([
				$entry => '1 200,00 €',
				"Dotation de l'exercice" => $dotation,
				'Cumul fin' => $dotation,
				'Valeur nette comptable au '.$date => $value,
				'Valeur nette fiscale au '.$date => $value,
			], $this->readAmounts($eAsset), $year);
			$this->assertEquals("Registre de l'exercice ".$year, $this->readTitle($eAsset));

		}

	}

	/** Le livre des recettes ne suit aucun plan : la fiche n'a ni montants du registre, ni titre. */
	public function testTheCashReceiptsBookHasNoRegister(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$this->applyRegime($eFinancialYear, \financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$eAsset = self::asset($this->findFinancialYearByYear('2026'), ['value' => 36000.0, 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL]);

		$this->assertEquals([], $this->readAmounts($eAsset));
		$this->assertEquals('', $this->readTitle($eAsset));

	}

	/**
	 * La fiche dit ce que dit le résumé des panneaux de cession, chaque valeur sous son nom à elle. Le nom du bien est dans le
	 * titre, et un bien sans amortissement n'a pas de valeur résiduelle à dire.
	 */
	public function testTheRecordSaysWhatTheSummarySays(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->tearDown();
			$this->setUp();

			$eFinancialYear = $this->findFinancialYearByYear('2026');
			$assets = $this->createAssets($eFinancialYear);

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			foreach($assets as $name => $eAsset) {

				$eAssetReplayed = $this->replayAsset($eAsset);
				$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').' : '.$name.', ';

				$summary = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.AssetUi::getSummary($this->eStructureReplayed, $eAssetReplayed).'</body>')->querySelectorAll('dt');
				$record = $this->readRecord($this->getDocument($eAssetReplayed));

				$this->assertTrue($summary->length > 3, $label.'témoin, le résumé a ses valeurs');
				$this->assertEquals($isCashReceipts === FALSE and $name !== 'en cours', isset($record['Mode fiscal']), $label.'le mode fiscal');

				foreach($summary as $dt) {

					$summaryLabel = $this->clean($dt->textContent);
					$isResumed = str_ends_with($summaryLabel, '(reprise)');
					$summaryLabel = preg_replace(["/^(Valeur d'acquisition|Base amortissable) \((HT|TTC)\)$/", '/^(Valeur nette comptable) au .*$/'], '$1', $summaryLabel);
					$value = $this->readParts($dt->nextElementSibling);

					if($summaryLabel === 'Libellé' or ($summaryLabel === 'Valeur résiduelle' and $eAsset['economicMode'] === Asset::WITHOUT)) {
						continue;
					}

					$recordLabel = match($summaryLabel) {
						'Numéro de compte' => 'Compte',
						'Date de mise en service' => $eAsset['isGrant'] ? "Date de la décision d'attribution" : "Date d'acquisition",
						"TVA déduite lors de l'acquisition ?" => 'TVA déduite',
						'Valeur résiduelle' => 'Base amortissable',
						'Durée économique' => $isCashReceipts ? 'Durée économique' : 'Mode économique',
						'Valeur nette comptable' => $isResumed ? 'Date de reprise' : $summaryLabel,
						'Date de reprise sur Ouvretaferme' => 'Date de reprise',
						"Immobilisation en cours (d'origine)" => 'Immobilisation en cours',
						default => $summaryLabel,
					};

					$valueRecord = preg_replace('/ € (HT|TTC)\b/', ' €', $record[$recordLabel] ?? 'absent');

					// Le numéro et le nom du compte, ou le mode et son dérogatoire, sont deux morceaux d'une même valeur. Un montant se
					// cherche entier : 0,00 € se lit aussi à la fin de 36 000,00 €.
					foreach(preg_split('/ - | \((?=avec )|(?<=dérogatoire)\)/', $value, flags: PREG_SPLIT_NO_EMPTY) as $part) {
						$this->assertTrue(preg_match('/(?:(?<!\d)(?<!\d )(?=\d)|(?=\D))'.preg_quote($part, '/').'/u', $valueRecord) === 1, $label.$summaryLabel.' : « '.$part.' » dans « '.$valueRecord.' »');
					}

				}

			}

		});

	}

	/** Chaque bien lié, le tiers et l'excédent réintégré ont leur rangée. */
	public function testTheRecordCitesWhatTheAssetIsLinkedTo(): void {

		$assets = $this->createAssets($this->findFinancialYearByYear('2026'));
		$assets['chantier'] = AssetLib::getById($assets['mis en service']['assetInProgress']['id']);

		foreach([
			['part conservée', 'Issue de la cession partielle de', 'vendu en partie - 4 800,00 €'],
			['vendu en partie', 'Part conservée', 'vendu en partie - 3 600,00 €'],
			['mis en service', 'Immobilisation en cours', 'chantier - 60 000,00 € 23100000'],
			['chantier', 'Immobilisation liée', 'mis en service - 60 000,00 € 21540000'],
			['titres', 'Bien apporté', 'apporté - 7 200,00 €'],
			['apporté', 'Titres reçus', "Titres reçus pour l'apport de apporté - 1 000,00 €"],
			['vendu', 'Tiers acquéreur', 'Acquéreur du décor'],
			['réintégré', 'Excédent réintégré restant à déduire', '500,00 €'],
		] as [$name, $label, $expected]) {
			$this->assertEquals($expected, $this->readRecord($this->getDocument($this->replayAsset($assets[$name])))[$label] ?? 'absent', $name.', '.$label);
		}

	}

	/** Une fiche peut n'avoir aucune mise en service : elle le dit, sans geste, là où une date qui se corrige porte le sien. */
	public function testAMissingStartDateIsSaid(): void {

		$eAsset = self::asset($this->findFinancialYearByYear('2026'));

		$this->assertEquals('01/01/2026 mise en service le 01/01/2026', $this->readRecord($this->getDocument($this->replayAsset($eAsset)))["Date d'acquisition"], 'témoin, une fiche qui a la sienne');

		// Sans build() : la saisie d'un bien daté l'exige, et des fiches antérieures à cette règle n'en ont pas. Un bien amorti
		// sans elle n'a pas de plan, que la page ne sait pas ouvrir : le cas prend un terrain
		$eAsset = self::asset($this->findFinancialYearByYear('2026'), self::LAND);
		Asset::model()->update($eAsset, ['startDate' => NULL]);

		$eAssetReplayed = $this->replayAsset($eAsset);
		$h = new AssetUi()->view($this->eStructureReplayed, $eAssetReplayed);

		$this->assertEquals('01/01/2026 mise en service non renseignée', $this->readRecord($this->getPhoneDocument($h))["Date d'acquisition"]);
		$this->assertFalse(str_contains($h, 'post-property="startDate"'), 'la date manquante ne se corrige pas ici');

	}

	/** L'historique donne le motif de chaque changement, ou dit qu'il manque. Une cession partielle n'en a pas à saisir. */
	public function testTheHistorySaysItsReason(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$eAsset = self::asset($eFinancialYear);

		// Sans build() : le cas ne lit que l'affichage de trois changements, dont un sans motif, antérieur au champ
		foreach([
			['2027-01-01', Revision::DURATION, 'Usage moins intensif'],
			['2028-01-01', Revision::DURATION, NULL],
			['2029-01-01', Revision::DEPRECIATION, NULL],
		] as [$date, $type, $reason]) {

			$eRevision = new Revision([
				'asset' => $eAsset,
				'financialYear' => $eFinancialYear,
				'type' => $type,
				'date' => $date,
				'amortizableBase' => 900.0,
				'durationOld' => 60,
				'durationNew' => 72,
				'reason' => $reason,
				'createdBy' => $this->getUser(),
			]);

			Revision::model()->insert($eRevision);

		}

		$eAssetReplayed = $this->replayAsset($eAsset);
		$document = $this->getPhoneDocument(new AssetUi()->view($this->eStructureReplayed, $eAssetReplayed, AssetUi::TAB_HISTORY));

		$this->assertEquals(
			['Usage moins intensif', 'Non précisé', ''],
			array_map(fn(\Dom\Element $cell) => $this->clean($cell->textContent), iterator_to_array($document->querySelectorAll('#asset-view .util-table-row-detail')))
		);

	}

	/** Un bien sans amortissement n'a pas de base : sa valeur résiduelle a sa rangée quand elle n'est pas nulle. */
	public function testTheResidualValueWithoutAmortization(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		foreach([[1000.0, '1 000,00 €'], [0.0, NULL]] as [$residualValue, $expected]) {

			$record = $this->readRecord($this->getDocument($this->replayAsset(self::asset($eFinancialYear, ['residualValue' => $residualValue] + self::LAND))));

			$this->assertEquals($expected, $record['Valeur résiduelle'] ?? NULL, 'résiduelle de '.$residualValue);

		}

	}

	/** Le coût de l'exercice ajoute les frais à la dotation, 180 et 1 200 sur cinq ans. Un bien sans frais n'en dit pas. */
	public function testTheCostOfTheExercise(): void {

		$eAsset = self::asset($this->findFinancialYearByYear('2026'));

		$this->assertFalse(isset($this->readRecord($this->getDocument($this->replayAsset($eAsset)))["Coût de l'exercice 2026"]), 'sans frais');

		$this->createExpense($eAsset);

		$this->assertEquals('420,00 € dont 180,00 € de frais et 240,00 € de dotation', $this->readRecord($this->getDocument($this->replayAsset($eAsset)))["Coût de l'exercice 2026"] ?? 'absent');

	}

	/** L'activité annexe : la catégorie et la part du bien, ou l'activité principale, chacune menant à son panneau. */
	public function testTheAncillaryActivityOfTheExercise(): void {

		$eAsset = self::asset($this->findFinancialYearByYear('2026'));

		$this->assertEquals(['absent', ''], $this->readAncillary($eAsset), 'sans activité annexe déclarée');

		$this->setAncillaryActivity();

		$this->assertEquals(['Non, activité agricole', '/asset/ancillary:create&asset='.$eAsset['id']], $this->readAncillary($eAsset));

		$eAncillary = new Ancillary(['asset' => $eAsset, 'financialYear' => $this->findFinancialYearByYear('2026')]);

		$fw = new \FailWatch();
		$eAncillary->build(AncillaryLib::getPropertiesCreate(), ['incomeCategory' => \account\Account::COMMERCIAL_SALES, 'partPercent' => '30']);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('affectation du décor refusée : '.json_encode($fw->get())));

		$eAncillary['createdBy'] = $this->getUser();
		AncillaryLib::create($eAncillary);

		$this->assertEquals(['Commerciale, ventes à 30 %', '/asset/ancillary:create&asset='.$eAsset['id']], $this->readAncillary($eAsset));

	}

	/** L'exercice ouvert devient celui d'une EARL au réel, qui déclare une activité annexe et y range un compte. */
	private function setAncillaryActivity(): void {

		\structure\Structure::getConnected()->conf(\account\Configuration::class)['hasAncillaryActivity'] = TRUE;

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		// Sans build() : la forme juridique et le régime d'un exercice qui porte des écritures ne se changent pas à l'écran
		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'legalCategory' => 6598,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => \financialYear\FinancialYear::IR,
		]);

		// Sans build() : une catégorie ne se propose que si un compte y est rangé, et le plan du décor n'en a aucun
		\account\AccountLib::create(new \account\Account([
			'financialYear' => $eFinancialYear,
			'class' => '70795',
			'description' => 'Ventes annexes du décor',
			'visible' => TRUE,
			'status' => \account\Account::ACTIVE,
			'incomeCategory' => \account\Account::COMMERCIAL_SALES,
			'createdBy' => $this->getUser(),
		]));

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

	}

	/** La rangée de l'activité annexe, sa valeur et l'adresse où elle mène. */
	private function readAncillary(Asset $eAsset): array {

		$item = array_find(
			iterator_to_array($this->getDocument($this->replayAsset($eAsset))->querySelectorAll('.util-record-item')),
			fn(\Dom\Element $item) => str_starts_with($this->clean($item->querySelector('.util-record-label')->textContent), "Activité annexe sur l'exercice 2026")
		);

		return ($item === NULL) ? ['absent', ''] : [$this->readParts($item->querySelector('.util-record-value')), $this->readAddress($item->querySelector('a'))];

	}

	/** Un frais de 180, imputé au bien comme le panneau l'envoie. */
	private function createExpense(Asset $eAsset): \journal\Operation {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		// Sans build() : un frais ne lit pas la contrepartie de son écriture, que la saisie demanderait
		$eOperation = new \journal\Operation([
			'accountNumber' => '6155',
			'accountLabel' => '61550000',
			'date' => '2026-03-02',
			'paymentDate' => '2026-03-02',
			'occurredAt' => '2026-03-02',
			'description' => 'Vidange',
			'amount' => 180.0,
			'type' => \journal\Operation::DEBIT,
			'financialYear' => $eFinancialYear,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'journalCode' => \journal\JournalCodeLib::getByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
		]);
		\journal\Operation::model()->insert($eOperation);

		$fw = new \FailWatch();
		$cExpense = ExpenseLib::buildCollection($eAsset, [$eOperation['id']], [$eOperation['id'] => '180']);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('frais du décor refusé : '.json_encode($fw->get())));
		ExpenseLib::createCollection($cExpense);

		return $eOperation;

	}

	/** Le rang d'un frais ouvre au téléphone un menu qui mène à son écriture et le retire du bien. */
	public function testTheMenuOfAnExpense(): void {

		$eAsset = self::asset($this->findFinancialYearByYear('2026'));
		$eOperation = $this->createExpense($eAsset);

		$eAssetReplayed = $this->replayAsset($eAsset, tab: AssetUi::TAB_EXPENSE);
		$document = $this->getPhoneDocument(new AssetUi()->view($this->eStructureReplayed, $eAssetReplayed, AssetUi::TAB_EXPENSE));

		$row = array_find(iterator_to_array($document->querySelectorAll('.asset-expense-table tr.util-table-row-open')), fn(\Dom\Element $row) => str_contains($row->textContent, 'Vidange'));

		if($this->assertDecorPresent($row !== NULL, 'le frais est dans son onglet') === FALSE) {
			return;
		}

		$this->assertEquals(["Voir l'écriture" => '/journal/operation/&id='.$eOperation['id'], 'Retirer' => '/asset/expense:doDelete'], $this->readMenu($row));

	}

	/** Le rang d'un bien financé ouvre un menu tant que son rattachement se supprime, et la fiche du bien ensuite. */
	public function testTheMenuOfAFinancedAsset(): void {

		$assets = $this->createAssets($this->findFinancialYearByYear('2026'));
		$url = '/immobilisation/'.$assets['camion']['id'];

		foreach([TRUE, FALSE] as $canDelete) {

			$eAsset = $this->replayAsset($assets['subvention']);

			$this->assertTrue($eAsset['cAllocation']->first()['canDelete'], 'témoin, le rattachement se supprime');
			$eAsset['cAllocation']->first()['canDelete'] = $canDelete;

			$link = array_find(iterator_to_array($this->getDocument($eAsset)->querySelectorAll('tr.util-table-row-open a.util-table-row-name')), fn(\Dom\Element $a) => $this->clean($a->textContent) === 'camion');

			if($this->assertDecorPresent($link !== NULL, 'le camion est un bien financé') === FALSE) {
				return;
			}

			$row = $link->closest('tr');

			if($canDelete) {
				$this->assertEquals(["Voir l'immobilisation" => $url, 'Supprimer le rattachement' => '/asset/allocation:doDelete'], $this->readMenu($row));
			} else {
				$this->assertEquals([], $this->readMenu($row));
				$this->assertEquals($url, $this->readAddress($row->querySelector('td:last-child a')), 'le chevron ouvre la fiche');
			}

		}

	}

	/** Le menu que le rang ouvre, chaque entrée son adresse. */
	private function readMenu(\Dom\Element $row): array {

		if($row->querySelector('.util-table-row-menu') === NULL) {
			return [];
		}

		$menu = [];

		foreach($row->querySelectorAll('.dropdown-list a.dropdown-item') as $a) {
			$menu[$this->clean($a->textContent)] = $this->readAddress($a);
		}

		return $menu;

	}

	/** L'adresse d'un lien, sans l'exercice qui la précède ni la structure. */
	private function readAddress(?\Dom\Element $a): string {

		$url = $a?->getAttribute('href') ?? $a?->getAttribute('data-ajax') ?? '';

		return preg_replace(['#^.*?(?=/(?:asset|journal|immobilisation)/)#', '#[?&]structure=\d+#'], '', $url);

	}

	/** Le numéro d'une fiche peut manquer au plan de l'exercice affiché : le compte prend le nom de son parent, sinon son seul numéro. */
	public function testTheAccountIsNamedByThePlanOfTheExercise(): void {

		$eAsset = $this->createAssets($this->findFinancialYearByYear('2026'))['terrain'];

		foreach(['2115' => '21150000 Terrains', '9999' => '99990000'] as $number => $expected) {

			// Sans build() : la saisie refuse un compte absent du plan, que celui d'un autre exercice peut porter
			Asset::model()->update($eAsset, ['accountNumber' => (string)$number, 'accountLabel' => $number.'0000']);

			$this->assertTrue(\account\Account::model()->whereClass((string)$number)->count() === 0, 'témoin, '.$number.' n\'est pas au plan');
			$this->assertEquals($expected, $this->readRecord($this->getDocument($this->replayAsset($eAsset)))['Compte'], (string)$number);

		}

	}

	/** La durée fiscale ne se dit que lorsqu'elle n'est pas celle du plan économique. */
	public function testTheFiscalDurationIsSaidWhenItDiffers(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		foreach([
			[60, 60, 'Linéaire 60 mois (soit 5 ans)', 'Linéaire'],
			[60, 84, 'Linéaire 60 mois (soit 5 ans)', 'Linéaire 84 mois (soit 7 ans)'],
			[60, 12, 'Linéaire 60 mois (soit 5 ans) · avec amortissement dérogatoire', 'Linéaire 12 mois'],
		] as [$economicDuration, $fiscalDuration, $economic, $fiscal]) {

			$record = $this->readRecord($this->getDocument($this->replayAsset(self::asset($eFinancialYear, ['economicDuration' => $economicDuration, 'fiscalDuration' => $fiscalDuration]))));

			$this->assertEquals([$economic, $fiscal], [$record['Mode économique'] ?? NULL, $record['Mode fiscal'] ?? NULL], $economicDuration.' et '.$fiscalDuration);

		}

	}

	/** Les montants ne sont estimés que tant que l'exercice n'est pas clos : 2025 l'est, 2026 non. */
	public function testAClosedExerciseIsNotEstimated(): void {

		$eAsset = self::asset($this->findFinancialYearByYear('2026'), ['acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01'], enteredBeforeResumeRule: TRUE);

		foreach(['2025' => FALSE, '2026' => TRUE] as $year => $isEstimated) {
			$this->assertEquals($isEstimated, str_contains($this->clean($this->getRegister($this->replayAsset($eAsset, year: (string)$year))->textContent), 'Montants estimés à la date de clôture'), (string)$year);
		}

	}

	/** Chaque geste du menu d'avant mène où il menait, les courants en disques et les autres sous « Plus d'actions ». */
	public function testEveryGestureIsOffered(): void {

		$assets = $this->createAssets($this->findFinancialYearByYear('2026'));

		$update = ["Modifier l'immobilisation" => '/asset/:update'];
		$expense = ['Imputer un frais' => '/asset/expense:create'];
		$dispose = ["Céder l'immobilisation" => '/asset/:dispose'];
		$revise = ["Modifier la durée d'amortissement" => '/asset/revision:create'];
		$depreciate = ['Constater une dépréciation' => '/asset/depreciation:create'];
		$delete = ["Supprimer l'immobilisation" => '/asset/:doDelete'];

		foreach([
			'camion' => [$update + $expense + $dispose, $revise + $depreciate + $delete],
			'semoir' => [$update + $expense + $dispose, $revise + $depreciate + $delete],
			'terrain' => [$update + $expense + $dispose, $depreciate + $delete],
			'subvention' => [$update + ['Rattacher à une immobilisation' => '/asset/allocation:create'], $revise + $depreciate + $delete],
			'en cours' => [[], ["Modifier l'immobilisation en cours" => '/asset/:update', 'Mettre en service' => '/asset/:create', "Supprimer l'immobilisation en cours" => '/asset/:doDelete']],
		] as $name => [$discs, $more]) {

			[$discsRead, $moreRead] = $this->readGestures($this->replayAsset($assets[$name]));

			$this->assertEquals($this->sortGestures($discs), $this->sortGestures($discsRead), $name.', les disques');
			$this->assertEquals($this->sortGestures($more), $this->sortGestures($moreRead), $name.', sous « Plus d\'actions »');

		}

	}

	/** Au livre des recettes, un bien n'a ni frais, ni durée, ni dépréciation. */
	public function testTheGesturesAtTheCashReceiptsBook(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->tearDown();
			$this->setUp();

			$eFinancialYear = $this->findFinancialYearByYear('2026');
			$this->applyRegime($eFinancialYear, \financialYear\FinancialYear::CASH_RECEIPTS, $hasVat);

			$eAsset = self::asset($this->findFinancialYearByYear('2026'), ['value' => 36000.0, 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL]);

			[$discs, $more] = $this->readGestures($this->replayAsset($eAsset));

			$this->assertEquals($this->sortGestures(["Modifier l'immobilisation" => '/asset/:update', "Céder l'immobilisation" => '/asset/:dispose']), $this->sortGestures($discs));
			$this->assertEquals(["Supprimer l'immobilisation" => '/asset/:doDelete'], $more);

		}

	}

	/** Qui consulte la comptabilité sans l'écrire n'a aucun geste, ni sur le nom du titre. */
	public function testAnObserverHasNoGesture(): void {

		$assets = $this->createAssets($this->findFinancialYearByYear('2026'));

		$this->assertTrue(str_contains(new AssetUi()->getHeader($this->replayAsset($assets['camion'])), 'post-property="description"'), 'témoin, qui écrit la comptabilité corrige le nom');

		$eUser = \user\UserLib::getByEmail(self::EMAIL_OBSERVER);
		$cMember = \structure\MemberLib::getActiveByUser($eUser);

		if($this->assertDecorPresent($cMember->offsetExists($this->eStructure['id']), 'le compte '.self::EMAIL_OBSERVER.' de F1') === FALSE) {
			return;
		}

		// Le rôle change dans les seules adhésions que ce processus garde en mémoire
		$cMember[$this->eStructure['id']]['role']['accounting'] = \structure\Role::LIMITED;

		try {

			$eAsset = $this->replayAsset($assets['camion'], $eUser);

			\user\ConnectionLib::setOnline($eUser);

			$this->assertEquals('', new AssetUi()->getUpdate($eAsset));
			$this->assertFalse(str_contains(new AssetUi()->getHeader($eAsset), 'post-property'), 'le nom ne se corrige pas');

		} finally {
			\structure\MemberLib::clearCache();
		}

	}

	/** Le plan au téléphone : un exercice par carte, sa valeur nette au bout, ses montants chacun sous leur nom, et le dérogatoire nul absent. */
	public function testThePlanReadsAsCards(): void {

		$assets = $this->createAssets($this->findFinancialYearByYear('2026'));

		$plan = $this->readPlan($assets['camion']);

		// 263 jours sur 360 la première année, le reste la sixième
		$this->assertEquals(['2026', '2027', '2028', '2029', '2030', '2031'], array_column($plan, 0));
		$this->assertEquals(['2026', 'base 36 000,00 €', 'taux 20 %', 'Amortissement éco 5 260,00 €', "Cumul d'amortissement éco 5 260,00 €", 'VNC fin 30 740,00 €'], $plan[0] ?? NULL);
		$this->assertEquals(['2031', 'base 36 000,00 €', 'taux 20 %', 'Amortissement éco 1 940,00 €', "Cumul d'amortissement éco 36 000,00 €", 'VNC fin 0,00 €'], $plan[5] ?? NULL);

		// Le dérogatoire n'a plus que sa reprise : sa dotation, nulle, reste au bureau
		$this->assertEquals([[
			'2026', 'base 10 000,00 €', 'taux 20 %', 'Amortissement éco 2 000,00 €', "Cumul d'amortissement éco 10 000,00 €",
			'Amortissement fiscal 1 373,12 €', "Cumul d'amortissement fiscal 10 000,00 €", 'Reprise dérogatoire 626,88 €', 'VNC fin 0,00 €',
		]], $this->readPlan($assets['semoir']));

	}

	/** Le plan du téléphone, un exercice par rang et une cellule par texte, celles qui se nomment ayant leur nom devant. */
	private function readPlan(Asset $eAsset): array {

		$eAssetReplayed = $this->replayAsset($eAsset);
		$table = $this->getDocument($eAssetReplayed)->querySelector('td[data-label="Amortissement éco"]')?->closest('table');

		if($this->assertDecorPresent($table !== NULL, 'le plan est sur la fiche') === FALSE) {
			return [];
		}

		return array_map(
			fn(\Dom\Element $row) => array_map(fn(\Dom\Element $cell) => trim($cell->getAttribute('data-label').' '.$this->clean($cell->textContent)), iterator_to_array($row->children)),
			iterator_to_array($table->querySelectorAll('tbody > tr'))
		);

	}

	/**
	 * Une fiche par cas : amortie, au dérogatoire repris, à l'excédent réintégré, sans amortissement et dépréciée, vendue à un
	 * tiers, vendue en partie et sa part conservée, apportée et ses titres, subvention affectée, en cours, mise en service
	 * depuis une autre en cours, acquise après l'exercice.
	 */
	private function createAssets(\financialYear\FinancialYear $eFinancialYear): array {

		$assets = [
			'camion' => ['value' => 36000.0, 'acquisitionDate' => '2026-04-08', 'startDate' => '2026-04-08'],
			'semoir' => self::RESUMED,
			'réintégré' => self::RESUMED,
			'terrain' => self::LAND,
			'vendu' => ['value' => 2400.0],
			'vendu en partie' => ['value' => 4800.0],
			'apporté' => ['value' => 7200.0],
			'subvention' => self::GRANT,
			'en cours' => ['accountNumber' => '231', 'accountLabel' => '23100000'] + self::LAND,
			'après l\'exercice' => self::LAND,
		];

		foreach($assets as $name => $input) {
			$assets[$name] = self::asset($eFinancialYear, $input + ['description' => $name]);
		}

		$eAssetInProgress = self::asset($eFinancialYear, ['accountNumber' => '231', 'accountLabel' => '23100000', 'description' => 'chantier'] + self::LAND);
		$assets['mis en service'] = self::asset($eFinancialYear, ['value' => 60000.0, 'description' => 'mis en service'], $eAssetInProgress);

		// Sans build() : seule la clôture d'un exercice écrit l'excédent réintégré, que le décor ne joue pas
		Asset::model()->update($assets['réintégré'], ['reintegratedAmortization' => 500.0]);

		// Sans build() : le formulaire borne le montant par la valeur à la clôture, que le décor ne pose pas
		DepreciationLib::create(new Depreciation([
			'asset' => $assets['terrain'],
			'financialYear' => $eFinancialYear,
			'amount' => 1500.0,
			'way' => Depreciation::DOTATION,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		]));

		$sale = ['disposalReason' => Asset::SALE, 'endedDate' => '2026-05-31', 'amountSold' => 1000.0];

		// Sans build() : il ne vérifierait que le nom, que le décor pose lui-même
		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Acquéreur du décor']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		AssetLib::dispose(AssetLib::getById($assets['vendu']['id']), $sale + ['thirdParty' => $eThirdParty['id']], simulate: FALSE);
		AssetLib::disposePartially(AssetLib::getById($assets['vendu en partie']['id']), 1200.0, $sale, simulate: FALSE);

		$assets['part conservée'] = Asset::model()
			->select(Asset::getSelection())
			->whereSplitFrom($assets['vendu en partie'])
			->get();

		$eAssetContributed = AssetLib::getById($assets['apporté']['id']);

		AssetLib::disposeFromInput($eAssetContributed, [
			'disposalReason' => Asset::CONTRIBUTION,
			'titlesAccount' => \account\AccountSetting::PARTICIPATING_INTERESTS_CLASS,
			'vatRate' => '20',
		] + $sale, sale: FALSE);

		$assets['titres'] = AssetLib::getContributionCounterpart(AssetLib::getById($assets['apporté']['id']));

		if($this->assertDecorPresent($assets['titres']->notEmpty(), 'les titres de l\'apport') === FALSE) {
			unset($assets['titres']);
		} else {
			$assets['titres'] = AssetLib::getById($assets['titres']['id']);
		}

		AllocationLib::create(new Allocation([
			'grant' => $assets['subvention'],
			'asset' => $assets['camion'],
			'amount' => 3000.0,
			'createdBy' => $this->getUser(),
		]));

		// Sans build() : la saisie refuse une date après l'exercice, où la consultation d'un exercice passé la trouve pourtant
		Asset::model()->whereId($assets['après l\'exercice']['id'])->update(['acquisitionDate' => '2027-02-01', 'startDate' => '2027-02-01']);

		return $assets;

	}

	/** La fiche telle que sa page la prépare. */
	private function replayAsset(Asset $eAsset, \user\User $eUser = new \user\User(), string $year = '2026', string $tab = AssetUi::TAB_PLAN): Asset {

		$data = new \stdClass();

		$thrown = $this->replayPage('asset/index', '/immobilisation/{id}', 'GET', $eUser->empty() ? $this->getUser() : $eUser, [
			'structure' => $this->eStructure['id'],
			'id' => $eAsset['id'],
			'financialYear' => $this->findFinancialYearByYear($year)['id'],
			'tab' => $tab,
		], data: $data);

		$this->eStructureReplayed = $data->eStructure;

		$this->assertEquals(\ViewAction::class, $thrown::class, 'la fiche s\'affiche : '.$this->describeThrown($thrown));

		return $this->getElementReplayed();

	}

	private function getDocument(Asset $eAsset): \Dom\HTMLDocument {
		return $this->getPhoneDocument(new AssetUi()->view($this->eStructureReplayed, $eAsset));
	}

	/** Les rangées d'une carte, chacune son libellé et sa valeur, précision comprise. */
	private function readRecord(\Dom\ParentNode $node): array {

		$items = [];

		foreach($node->querySelector('.util-record-list')->children as $item) {
			$items[$this->clean($item->querySelector('.util-record-label')->textContent)] = $this->readParts($item->querySelector('.util-record-value'));
		}

		return $items;

	}

	/** Une valeur et sa précision, séparées comme l'écran les sépare. */
	private function readParts(\Dom\Element $value): string {
		return $this->clean(implode(' ', array_map(fn(\Dom\Node $node) => $node->textContent, iterator_to_array($value->childNodes))));
	}

	/** Le bloc du registre de l'exercice, sous son titre. */
	private function getRegister(Asset $eAsset, bool $isPhone = TRUE): ?\Dom\Element {

		$document = $isPhone ? $this->getDocument($eAsset) : $this->getDesktopDocument(new AssetUi()->view($this->eStructureReplayed, $eAsset));

		return array_find(
			iterator_to_array($document->querySelectorAll('.util-label')),
			fn(\Dom\Element $title) => str_starts_with($this->clean($title->textContent), "Registre de l'exercice")
		)?->parentElement;

	}

	/** Les montants du registre, ceux du téléphone et du bureau, chacun son nom suivi de sa date. */
	private function readAmounts(Asset $eAsset, string $year = '2026'): array {

		$eAssetReplayed = $this->replayAsset($eAsset, year: $year);
		$read = [];

		foreach([TRUE, FALSE] as $isPhone) {

			$amounts = [];
			$register = $this->getRegister($eAssetReplayed, $isPhone);

			foreach($register === NULL ? [] : $this->readRecord($register) as $label => $value) {
				[$amount, $date] = preg_split('/ (?=au )/', $value) + [1 => ''];
				$amounts[trim($label.' '.$date)] = $amount;
			}

			$read[] = $amounts;

		}

		$this->assertEquals($read[0], $read[1], 'les mêmes montants au téléphone et au bureau');

		return $read[0];

	}

	/** Le titre de ces montants. */
	private function readTitle(Asset $eAsset, string $year = '2026'): string {
		return $this->clean($this->getRegister($this->replayAsset($eAsset, year: $year))?->querySelector('.util-label')->textContent ?? '');
	}

	/** Une caractéristique de la fiche, sous son libellé suivi de sa date. */
	private function readValue(Asset $eAsset, string $label, string $year = '2026'): ?string {

		$record = $this->readRecord($this->getDocument($this->replayAsset($eAsset, year: $year)));

		foreach($record as $name => $value) {

			[$amount, $date] = preg_split('/ (?=au )/', $value) + [1 => ''];

			if(trim($name.' '.$date) === $label) {
				return $amount;
			}

		}

		return NULL;

	}

	// Sans build() : la dotation d'un exercice s'écrit à sa clôture, que le décor ne joue pas
	private function amortize(Asset $eAsset, \financialYear\FinancialYear $eFinancialYear, float $amount): void {

		$eAmortization = new Amortization([
			'asset' => $eAsset,
			'financialYear' => $eFinancialYear,
			'type' => Amortization::ECONOMIC,
			'date' => $eFinancialYear['endDate'],
			'amount' => $amount,
		]);

		Amortization::model()->insert($eAmortization);

	}

	/** Ce qui sépare deux lignes, champ par champ : chaque montant de la première, puis celui de la seconde. */
	private function diffRows(array $register, array $record, string $path = ''): array {

		$diff = [];

		foreach(array_unique([...array_keys($register), ...array_keys($record)]) as $key) {

			$valueRegister = $register[$key] ?? NULL;
			$valueRecord = $record[$key] ?? NULL;

			if(is_array($valueRegister) and is_array($valueRecord)) {
				$diff += $this->diffRows($valueRegister, $valueRecord, $path.$key.'.');
			} else if($valueRegister instanceof \Element and $valueRecord instanceof \Element) {

				if($valueRegister->is($valueRecord) === FALSE) {
					$diff[$path.$key] = [$valueRegister['id'], $valueRecord['id']];
				}

			} else if($valueRegister !== $valueRecord) {
				$diff[$path.$key] = [$valueRegister, $valueRecord];
			}

		}

		return $diff;

	}

	/** Les gestes de la fiche, chacun son adresse : ceux des disques, puis ceux de « Plus d'actions ». */
	private function readGestures(Asset $eAsset): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new AssetUi()->getUpdate($eAsset).'</body>');

		$read = function(string $selector) use($document): array {

			$gestures = [];

			foreach($document->querySelectorAll($selector) as $a) {
				$url = $a->getAttribute('href') ?? $a->getAttribute('data-ajax');
				$gestures[$this->clean($a->textContent)] = preg_replace('#^.*(/asset/[^?&]*).*$#', '$1', (string)$url);
			}

			return $gestures;

		};

		return [$read('.util-discs > .util-disc-link:not([data-dropdown])'), $read('.util-discs > .dropdown-list > .dropdown-item')];

	}

	private function sortGestures(array $gestures): array {

		ksort($gestures);

		return $gestures;

	}

	private function clean(string $text): string {
		return trim(preg_replace('/[\s\x{00a0}\x{202f}]+/u', ' ', $text));
	}

}
?>
