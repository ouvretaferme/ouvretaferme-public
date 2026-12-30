<?php
namespace asset;

require_once(LIME_DIRECTORY.'/main/main/test/PhoneFixture.php');

/**
 * Le registre et les acquisitions au téléphone : un bien donne ses dates, sa valeur d'acquisition et sa valeur nette, et le
 * total d'un compte, au-dessus de ses biens, tous les montants que le bureau écrit sur le rang d'après eux.
 *
 * Sur F5 : 2025 clos, 2026 ouvert. Montants posés à la main.
 *
 * Lancement : dev/test package=asset file=PhoneRegister
 */
class PhoneRegisterTest extends AssetFixtureTest {

	use \main\PhoneFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const LAND = ['accountNumber' => '211', 'accountLabel' => '21100000', 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL];

	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline($this->getUser());

	}

	/**
	 * Au 2154 : 10 000 en service en 2022, repris au 01/01/2026 à 8 000 et 626,88 de dérogatoire, que 2026 reprend, et 1 200
	 * acquis le 01/01/2026, amorti de 240.
	 */
	public function testTheTotalOfAnAccountSaysEveryAmount(): void {

		$eFinancialYear = $this->createAssets();

		$document = $this->getPhoneDocument($this->getTable($eFinancialYear));

		$this->assertEquals([
			'Valeur au début' => '10 000,00 €',
			'Acquisition ou apport' => '1 200,00 €',
			'Cumul antérieur' => '8 000,00 €',
			"Dotation de l'exercice" => '2 240,00 €',
			'Cumul fin' => '10 240,00 €',
			'Valeur nette comptable' => '960,00 €',
			'Dérogatoires, cumul antérieur' => '626,88 €',
			'Dérogatoires, reprise' => '626,88 €',
			'Valeur nette fiscale' => '960,00 €',
		], $this->readTotal($document, '21540000'));

	}

	/** Chaque compte ouvre ses biens au téléphone et les ferme au bureau, avec le même total, et le total général est le dernier. */
	public function testTheTotalOpensItsAccount(): void {

		$eFinancialYear = $this->createAssets();
		self::asset($eFinancialYear, ['description' => 'terrain', 'value' => 1000.0] + self::LAND);

		$h = $this->getTable($eFinancialYear);

		$readNames = fn(\Dom\HTMLDocument $document) => array_map(fn(\Dom\Element $row) => $this->clean(($row->querySelector('a') ?? $row->children[0])->textContent), iterator_to_array($document->querySelectorAll('tbody > tr')));

		$names = $readNames($this->getPhoneDocument($h));

		$this->assertEquals(['21100000', 'terrain', '21540000', 'repris', 'neuf', 'Totaux'], array_map(fn(string $name) => strtok($name, ' '), $names));
		$this->assertEquals([$names[1], $names[0], $names[3], $names[4], $names[2], $names[5]], $readNames($this->getDesktopDocument($h)));

		$document = $this->getPhoneDocument($h);
		$sum = [];

		foreach(['21100000', '21540000'] as $account) {
			foreach($this->readTotal($document, $account) as $label => $amount) {
				$sum[$label] = round(($sum[$label] ?? 0.0) + $this->parse($amount), 2);
			}
		}

		$general = array_map($this->parse(...), $this->readTotal($document, 'Totaux'));

		ksort($sum);
		ksort($general);

		$this->assertEquals($sum, $general, 'le total général est la somme des comptes');

	}

	/**
	 * Au 2110 : 60 000 acquis en 2025, dépréciés de 1 500 cette année-là, dont 2026 reprend 400, et 30 000 dépréciés de 900 en
	 * 2026. Au 2154 : 2 400 acquis le 01/01/2026 et vendus le 31/05, amortis de cinq mois à 40.
	 */
	public function testTheTotalSaysTheDepreciationsAndTheDisposal(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		$eAssetRecovered = self::asset($eFinancialYear, ['description' => 'terrain repris', 'value' => 60000.0, 'acquisitionDate' => '2025-01-01', 'startDate' => '2025-01-01'] + self::LAND, enteredBeforeResumeRule: TRUE);
		$eAssetDepreciated = self::asset($eFinancialYear, ['description' => 'terrain déprécié', 'value' => 30000.0] + self::LAND);
		$eAssetSold = self::asset($eFinancialYear, ['description' => 'vendu', 'value' => 2400.0]);

		$eFinancialYearClosed = $this->findFinancialYearByYear('2025');
		self::beforeClosing($eFinancialYearClosed, fn() => $this->depreciate($eAssetRecovered, $eFinancialYearClosed, Depreciation::DOTATION, 1500.0));

		$this->depreciate($eAssetRecovered, $eFinancialYear, Depreciation::RECOVERY, 400.0);
		$this->depreciate($eAssetDepreciated, $eFinancialYear, Depreciation::DOTATION, 900.0);

		AssetLib::dispose(AssetLib::getById($eAssetSold['id']), ['disposalReason' => Asset::SALE, 'endedDate' => '2026-05-31', 'amountSold' => 1000.0], simulate: FALSE);

		$document = $this->getPhoneDocument($this->getTable($eFinancialYear));

		$this->assertEquals([
			'Valeur au début' => '60 000,00 €',
			'Acquisition ou apport' => '30 000,00 €',
			'Dépréciations, cumul antérieur' => '1 500,00 €',
			'Dépréciations, dotation' => '900,00 €',
			'Dépréciations, reprise' => '400,00 €',
			'Dépréciations, cumul fin' => '2 000,00 €',
			'Valeur nette comptable' => '88 000,00 €',
			'Valeur nette fiscale' => '88 000,00 €',
		], $this->readTotal($document, '21100000'));

		$this->assertEquals([
			'Acquisition ou apport' => '2 400,00 €',
			"Dotation de l'exercice" => '200,00 €',
			'Cumul fin' => '200,00 €',
			'Diminution de valeur brute' => '2 400,00 €',
		], $this->readTotal($document, '21540000'), 'un compte vidé n\'a plus de valeur nette');

		$this->assertEquals(['acquis et mis en service le 01/01/2026 · linéaire · 60 mois', ["Valeur d'acquisition" => '2 400,00 €']], $this->readAsset($document, 'vendu'));
		$this->assertEquals(['acquis et mis en service le 01/01/2025 · sans amortissement', ["Valeur d'acquisition" => '60 000,00 €', 'Dépréciations, cumul fin' => '1 100,00 €', 'Valeur nette comptable' => '58 900,00 €']], $this->readAsset($document, 'terrain repris'));

		foreach([$document, $this->getDesktopDocument($this->getTable($eFinancialYear))] as $documentRead) {
			$this->assertTrue(str_contains($this->clean($this->findAsset($documentRead, 'vendu')->textContent), 'Vente le 31/05/2026'), 'la sortie est datée, au téléphone et au bureau');
		}

	}

	/** Un terrain de 1 000 déprécié de 1 400 vaut -400, sur son rang et au total de son compte. L'ordinateur laisse la case vide. */
	public function testANegativeNetValueKeepsItsSign(): void {

		$eFinancialYear = $this->createAssets();

		$eAsset = self::asset($eFinancialYear, ['description' => 'terrain', 'value' => 1000.0] + self::LAND);
		$this->depreciate($eAsset, $eFinancialYear, Depreciation::DOTATION, 1400.0);

		$h = $this->getTable($eFinancialYear);
		$document = $this->getPhoneDocument($h);

		$this->assertEquals('-400,00 €', $this->readAsset($document, 'terrain')[1]['Valeur nette comptable'] ?? NULL, 'le bien');

		$account = $this->readTotal($document, '21100000');
		$general = $this->readTotal($document, 'Totaux');

		$this->assertEquals(['-400,00 €', '-400,00 €'], [$account['Valeur nette comptable'] ?? '', $account['Valeur nette fiscale'] ?? ''], 'le total du compte');
		$this->assertEquals(['560,00 €', '560,00 €'], [$general['Valeur nette comptable'] ?? '', $general['Valeur nette fiscale'] ?? ''], 'le total du tableau, avec les 960 du 2154');

		$desktop = $this->clean($this->getDesktopDocument($h)->querySelector('tbody')->textContent);

		$this->assertTrue(str_contains($desktop, '1 400,00'), 'témoin, le bureau montre la dépréciation');
		$this->assertFalse(str_contains($desktop, '-400,00'), 'mais pas la valeur négative');

	}

	/** Le total général lit ses montants dans l'ordre des colonnes du bureau, avec une dépréciation, une sortie et du dérogatoire. */
	public function testTheAmountsFollowTheColumns(): void {

		$eFinancialYear = $this->createAssets();

		$this->depreciate(self::asset($eFinancialYear, ['description' => 'terrain', 'value' => 5000.0] + self::LAND), $eFinancialYear, Depreciation::DOTATION, 700.0);

		$eAssetSold = self::asset($eFinancialYear, ['description' => 'vendu', 'value' => 2400.0]);
		AssetLib::dispose(AssetLib::getById($eAssetSold['id']), ['disposalReason' => Asset::SALE, 'endedDate' => '2026-05-31', 'amountSold' => 1000.0], simulate: FALSE);

		$h = $this->getTable($eFinancialYear);
		$amounts = $this->readTotal($this->getPhoneDocument($h), 'Totaux');

		$this->assertEquals([
			'Valeur au début', 'Acquisition ou apport', 'Cumul antérieur', "Dotation de l'exercice", 'Cumul fin', 'Diminution de valeur brute',
			'Dépréciations, dotation', 'Dépréciations, cumul fin', 'Valeur nette comptable', 'Dérogatoires, cumul antérieur', 'Dérogatoires, reprise', 'Valeur nette fiscale',
		], array_keys($amounts));

		$columns = [];

		foreach(array_slice(iterator_to_array($this->getDesktopDocument($h)->querySelector('tbody:last-child > tr:last-child')->children), 1) as $cell) {

			$amount = $this->clean($cell->textContent);

			if($amount !== '' and $this->parse($amount) !== 0.0) {
				$columns[] = $this->parse($amount);
			}

		}

		$this->assertEquals($columns, array_values(array_map($this->parse(...), $amounts)), 'les colonnes du bureau, de gauche à droite');

	}

	/** Une subvention est attribuée, et ses modes ne se disent qu'une fois quand ils sont les mêmes. */
	public function testAGrantIsGranted(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		self::asset($eFinancialYear, ['description' => 'aide', 'accountNumber' => '131', 'accountLabel' => '13100000', 'value' => 6000.0]);

		$this->assertEquals('attribuée le 01/01/2026 · linéaire · 60 mois', $this->readAsset($this->getPhoneDocument($this->getTable($eFinancialYear, 'grant')), 'aide')[0]);

	}

	private function getTable(\financialYear\FinancialYear $eFinancialYear, string $type = 'asset'): string {
		return new AmortizationUi()->getDepreciationTable(\structure\Structure::getConnected(), AmortizationLib::getByFinancialYear($eFinancialYear, $type));
	}

	/** Le rang d'un bien, celui dont le nom mène à la fiche. */
	private function findAsset(\Dom\HTMLDocument $document, string $name): \Dom\Element {

		$link = array_find(
			iterator_to_array($document->querySelectorAll('tbody a[href*="/immobilisation/"]')),
			fn(\Dom\Element $a) => $this->clean($a->textContent) === $name
		);

		if($link === NULL) {
			throw new \Exception('Asset '.$name.' is not in the register');
		}

		return $link->closest('tr');

	}

	/** Un bien dans la carte : ses caractéristiques, puis ses montants sous leur nom. */
	private function readAsset(\Dom\HTMLDocument $document, string $name): array {

		$row = $this->findAsset($document, $name);

		return [$this->clean($row->children[1]->textContent), $this->readAmounts($row)];

	}

	/** Les montants du total d'un compte, celui de la carte. */
	private function readTotal(\Dom\HTMLDocument $document, string $accountLabel): array {

		$total = array_find(
			iterator_to_array($document->querySelectorAll('tbody > tr:first-child')),
			fn(\Dom\Element $row) => str_starts_with($this->clean($row->textContent), $accountLabel)
		);

		return $this->assertDecorPresent($total !== NULL, 'le total du '.$accountLabel) ? $this->readAmounts($total) : [];

	}

	private function readAmounts(\Dom\Element $row): array {

		$amounts = [];

		foreach($row->querySelectorAll('td[data-label]') as $cell) {

			$amount = $this->clean($cell->textContent);

			// Le socle retire de la carte une cellule vide, son nom avec elle
			if($amount !== '') {
				$amounts[$cell->getAttribute('data-label')] = $amount;
			}

		}

		return $amounts;

	}

	private function parse(string $amount): float {
		return (float)strtr($amount, [' ' => '', '€' => '', ',' => '.']);
	}

	// Sans build() : le formulaire borne le montant par la valeur à la clôture, que le décor ne pose pas
	private function depreciate(Asset $eAsset, \financialYear\FinancialYear $eFinancialYear, string $way, float $amount): void {

		DepreciationLib::create(new Depreciation([
			'asset' => AssetLib::getById($eAsset['id']),
			'financialYear' => $eFinancialYear,
			'amount' => $amount,
			'way' => $way,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		]));

	}

	/** Un bien entré avant l'exercice ou dans l'exercice, et celui qui ne vaut plus rien le dit. */
	public function testAnAssetSaysItsValues(): void {

		$document = $this->getPhoneDocument($this->getTable($this->createAssets()));

		$this->assertEquals([
			'acquis et mis en service le 01/01/2022 · linéaire, fiscal dégressif · 60 mois',
			["Valeur d'acquisition" => '10 000,00 €', 'Valeur nette comptable' => '0,00 €'],
		], $this->readAsset($document, 'repris'));

		$this->assertEquals([
			'acquis et mis en service le 01/01/2026 · linéaire · 60 mois',
			["Valeur d'acquisition" => '1 200,00 €', 'Valeur nette comptable' => '960,00 €'],
		], $this->readAsset($document, 'neuf'));

	}

	/** Les acquisitions de l'exercice : la valeur, la base dessous, et le total. */
	public function testTheAcquisitionsSayTheirBase(): void {

		$eFinancialYear = $this->createAssets();

		$document = $this->getPhoneDocument(new RegisterUi()->getAcquisitionTable(\structure\Structure::getConnected(), AssetLib::getAcquisitions($eFinancialYear, 'asset'), 'asset'));

		$row = array_find(iterator_to_array($document->querySelectorAll('tbody > tr')), fn(\Dom\Element $row) => str_contains($row->textContent, 'neuf'));

		if($this->assertDecorPresent($row !== NULL, 'le bien neuf est une acquisition') === FALSE) {
			return;
		}

		$this->assertEquals('21540000 '.\account\AccountLib::askByClass('215')['description'].' · LIN · 60 · 01/01/2026', $this->clean($row->querySelector('.util-annotation')->textContent), 'le compte et son nom, que le bureau donne au survol');
		$this->assertEquals('1 200,00', $this->clean($row->querySelector('.util-table-stack-action-text')->textContent));
		$this->assertEquals('1 200,00', $this->clean($row->querySelector('.util-table-compare-before')->textContent));

		$total = $document->querySelector('tbody > tr:last-child');

		$this->assertEquals(
			['1 200,00', '1 200,00'],
			[$this->clean($total->querySelector('.util-table-stack-action-text')?->textContent ?? ''), $this->clean($total->querySelector('.util-table-compare-before')?->textContent ?? '')],
			'le total des valeurs, et des bases dessous'
		);

	}

	private function createAssets(): \financialYear\FinancialYear {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		self::asset($eFinancialYear, ['description' => 'repris', 'value' => 10000.0, 'acquisitionDate' => '2022-01-01', 'startDate' => '2022-01-01', 'fiscalMode' => Asset::DEGRESSIVE, 'resumeDate' => '2026-01-01']);
		self::asset($eFinancialYear, ['description' => 'neuf']);

		return $eFinancialYear;

	}

	private function clean(string $text): string {
		return trim(preg_replace('/[\s\x{00a0}\x{202f}]+/u', ' ', $text));
	}

}
?>
