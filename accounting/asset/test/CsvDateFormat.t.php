<?php
namespace asset;

/**
 * Les dates du CSV d'immobilisations, qui viennent du tableur d'un client.
 *
 * Le produit documente AAAA-MM-JJ, mais les fichiers réels arrivent dans le format du tableur de
 * celui qui les a exportés, et la même colonne change de séparateur d'un export à l'autre. La
 * lecture passait par strtotime(), qui n'en connaît qu'une partie : ce qu'il refuse ressort en
 * FALSE, et date('Y-m-d', FALSE) rend le 1er janvier 1970. Une date que personne n'a saisie
 * entrait donc dans le plan d'amortissement sans qu'aucun message ne la signale.
 *
 * Lancement : dev/test package=asset file=CsvDateFormat
 */
class CsvDateFormatTest extends \account\AccountingTest {

	private const HEAD = 'account,description,value,economic_mode,economic_duration,economic_amortization,fiscal_mode,fiscal_duration,acquisition_date,start_date,residual_value';

	public function setUp(): void {

		parent::setUp();

		// Les biens de juin 2026 s'importent dans l'exercice ouvert du jour, qui doit être celui de leur mise en service
		$this->setClock('2026-12-20 10:00:00');

		$this->eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		\structure\Structure::getConnected()['eFinancialYear'] = $this->eStructure['eFinancialYear'];

	}

	private function upload(array $lines, string $head = self::HEAD): array {

		$file = tempnam(sys_get_temp_dir(), 'csv-').'.csv';
		file_put_contents($file, implode("\n", array_merge([$head], $lines)));

		\Upload::simulate('csv', file_get_contents($file), 'test.csv');

		CsvLib::uploadAssets($this->eStructure);

		unset($_FILES['csv']);
		unlink($file);

		$data = CsvLib::getAssets($this->eStructure, $this->eStructure['eFinancialYear']);

		CsvLib::reset($this->eStructure);

		return $data ?? [];

	}

	/** Les formats qu'un tableur français produit, séparateur au choix, zéro de tête facultatif. */
	public function testFrenchFormatsAreConverted(): void {

		$values = [
			'23-06-2026' => '2026-06-23',
			'23/06/2026' => '2026-06-23',
			'23.06.2026' => '2026-06-23',
			'5-6-2026' => '2026-06-05',
			'05/05/2026' => '2026-05-05',
		];

		foreach($values as $value => $expected) {
			$this->assertEquals($expected, \main\CsvLib::formatDateField($value), 'converti : '.$value);
		}

	}

	/** Le format de la base traverse sans être touché. */
	public function testDatabaseFormatIsUntouched(): void {

		$this->assertEquals('2026-06-23', \main\CsvLib::formatDateField('2026-06-23'));

	}

	/**
	 * Ce qui n'est pas une date ressort tel quel, et n'est pas deviné.
	 *
	 * C'est build() qui refuse ensuite, et son refus nomme la colonne : l'écran de prévisualisation
	 * montre alors la valeur fautive en rouge. Une conversion approximative la remplacerait par une
	 * date plausible que plus personne ne pourrait rattacher au fichier d'origine.
	 */
	public function testUnreadableValuesStayRaw(): void {

		$values = ['juin 2026', '23/06-2026', '2026', 'n/a', ''];

		foreach($values as $value) {
			$this->assertEquals($value, \main\CsvLib::formatDateField($value), 'laissé brut : '.$value);
		}

		$this->assertEquals(NULL, \main\CsvLib::formatDateField(NULL));

	}

	/**
	 * ⚠️ Le 1er janvier 1970 ne doit plus jamais sortir de la lecture d'une date.
	 *
	 * C'est la valeur que rendait l'ancienne chaîne strtotime() + date() sur tout ce qu'elle ne
	 * savait pas lire. Le test garde la trace du cas, qui ne se voit pas à l'écran : la date était
	 * plausible, seule son année trahissait le défaut.
	 */
	public function testNothingIsDatedFrom1970(): void {

		$values = ['juin 2026', '23/06-2026', 'n/a', '00-00-0000'];

		foreach($values as $value) {
			$this->assertDiffer('1970-01-01', \main\CsvLib::formatDateField($value), 'pas de repli sur 1970 : '.$value);
		}

	}

	/**
	 * Une date au format du tableur traverse tout l'import, pas seulement le helper.
	 *
	 * Le cas mesuré : le fichier d'un client, exporté en JJ-MM-AAAA, dont chaque ligne datait
	 * pourtant correctement. C'est JJ/MM/AAAA qui tombait en 1970 sans que rien ne le dise.
	 */
	public function testFrenchDatesGoThroughTheWholeImport(): void {

		foreach(['23-06-2026', '23/06/2026', '23.06.2026'] as $value) {

			$assets = $this->upload(['2154,Balance,100.00,L,84,0,L,84,'.$value.','.$value.',0'])['import'] ?? [];
			$asset = reset($assets);

			$this->assertEquals('2026-06-23', $asset['acquisitionDate'] ?? NULL, 'date d\'acquisition lue : '.$value);
			$this->assertEquals('2026-06-23', $asset['startDate'] ?? NULL, 'date de mise en service lue : '.$value);
			$this->assertEquals(0, count($asset['errors'] ?? []), 'sans erreur : '.$value);

		}

	}

	/**
	 * Une date illisible est refusée en nommant sa colonne, et ne fait pas tomber l'écran.
	 *
	 * L'écran affiche la valeur fautive en rouge quand l'erreur nomme la colonne : c'est ce nom
	 * qui distingue la ligne signalée de la ligne muette.
	 */
	public function testUnreadableDateIsRefusedByName(): void {

		$assets = $this->upload(['2154,Balance,100.00,L,84,0,L,84,juin 2026,juin 2026,0'])['import'] ?? [];
		$asset = reset($assets);

		$errors = implode(' ', $asset['errors'] ?? []);

		$this->assertTrue(str_contains($errors, 'acquisitionDate'), 'la colonne est nommée : '.$errors);
		$this->assertDiffer('1970-01-01', $asset['acquisitionDate'] ?? NULL, 'et la valeur n\'est pas datée de 1970');

	}

	/**
	 * ⚠️ Une date absente ne fait pas tomber l'écran de prévisualisation.
	 *
	 * acquisitionDate et startDate sont nullables au schéma : build() ne les refuse pas, aucune
	 * erreur ne les nomme, et l'écran les affichait donc par le chemin normal. util\DateUi::numeric()
	 * n'accepte pas NULL, et l'exception emportait la page entière (vu en production le 07/09/2026).
	 */
	public function testMissingDateDoesNotBreakTheScreen(): void {

		$assets = $this->upload(['2154,Balance,100.00,L,84,0,L,84,,,0'])['import'] ?? [];
		$asset = reset($assets);

		$this->assertEquals(NULL, $asset['acquisitionDate'], 'la date reste vide');
		$this->assertEquals('-', new CsvUi()->displayDate($asset['acquisitionDate']), 'et s\'affiche sans lever');

	}

	/**
	 * ⚠️ Un mode d'amortissement illisible est refusé, il ne lève pas.
	 *
	 * build() ne pose pas une propriété qu'il refuse, et isExcessProfile() lit les deux modes :
	 * l'import levait « PropertyList economicMode, fiscalMode are not set » avant que le FailWatch
	 * n'ait rendu son refus (vu en production le 07/09/2026).
	 */
	public function testUnreadableModeIsRefusedByName(): void {

		$assets = $this->upload(['2154,Balance,100.00,X,84,0,X,84,2026-06-23,2026-06-23,0'])['import'] ?? [];
		$asset = reset($assets);

		$errors = implode(' ', $asset['errors'] ?? []);

		$this->assertTrue(str_contains($errors, 'economicMode'), 'la colonne est nommée : '.$errors);

		// La ligne étant comptée en erreur, doCreateAssets() renvoie sur la prévisualisation sans
		// jamais appeler importAssets(). Le test s'arrête ici : importAssets() ouvre sa propre
		// transaction, qui se bloque sur celle que tient AccountingTest.
		$this->assertTrue(($asset['errors'] ?? []) !== [], 'l\'import est barré en amont');

	}

	/**
	 * Un compte non amortissable entre sans plan, il ne fait plus échouer la ligne.
	 *
	 * Le cas mesuré : le fichier d'un client portait deux aménagements de parking au compte 2125,
	 * « Agencements aménagements terrains permanents (non amortissables) », avec une durée de 120
	 * mois. Le produit refusait la ligne (« Le numéro de compte sélectionné ne permet pas
	 * d'amortissement »), ce qui privait le registre d'une immobilisation qui existe bel et bien.
	 * Elle est reprise sans plan, comme le produit le fait déjà d'une immobilisation en cours.
	 */
	public function testNonAmortizableAccountIsImportedWithoutPlan(): void {

		$assets = $this->upload(['2125,Parking,1857.91,L,120,0,L,120,2024-03-17,2024-03-17,0'])['import'] ?? [];
		$asset = reset($assets);

		$this->assertEquals([], $asset['errors'] ?? NULL, 'la ligne n\'est plus refusée');
		$this->assertEquals(Asset::WITHOUT, $asset['economicMode'], 'et passe sans amortissement');
		$this->assertEquals(Asset::WITHOUT, $asset['fiscalMode'], 'des deux côtés');
		$this->assertEquals(0, $asset['economicDuration'], 'la durée du fichier est ignorée');
		$this->assertEquals('2125', $asset['nonAmortizableAccount'], 'et le compte est nommé, pour que l\'écran le dise');

	}

	/** Le compte voisin, lui, s'amortit : la bascule ne doit pas déborder sur 2121. */
	public function testAmortizableAccountKeepsItsPlan(): void {

		$assets = $this->upload(['2121,Cloture,1885.00,L,120,0,L,120,2024-02-16,2024-02-16,0'])['import'] ?? [];
		$asset = reset($assets);

		$this->assertEquals(Asset::LINEAR, $asset['economicMode'], 'le mode du fichier est gardé');
		$this->assertEquals(120, $asset['economicDuration'], 'et sa durée aussi');
		$this->assertEquals(NULL, $asset['nonAmortizableAccount'], 'aucun avertissement à afficher');

	}

	/** Un mode « sans » déjà écrit dans le fichier ne déclenche aucun avertissement. */
	public function testAccountAlreadyWithoutRaisesNoWarning(): void {

		$assets = $this->upload(['2125,Parking,1857.91,S,0,0,S,0,2024-03-17,2024-03-17,0'])['import'] ?? [];
		$asset = reset($assets);

		$this->assertEquals(Asset::WITHOUT, $asset['economicMode'], 'le mode est celui du fichier');
		$this->assertEquals(NULL, $asset['nonAmortizableAccount'], 'rien n\'a été changé, rien à signaler');

	}

	/**
	 * Une ligne plus longue que l'en-tête garde ses valeurs : elle recevait les titres des colonnes à la place. Les cellules
	 * vides qu'un tableur ajoute ne comptent pas, une cellule remplie barre l'import et se dit.
	 */
	public function testLineLongerThanTheHead(): void {

		$line = '2154,Tracteur,1200.00,L,60,0,L,60,2026-06-23,2026-06-23,0';

		$data = $this->upload([$line, $line.',,', $line.', ,oubli']);

		$this->assertEquals([[], [], ['extraCells']], array_column($data['import'] ?? [], 'errors'), 'seule la cellule remplie est refusée');
		$this->assertEquals(['Tracteur', 'Tracteur', 'Tracteur'], array_column($data['import'], 'description'), 'et chaque ligne garde ses valeurs');
		$this->assertEquals(1, $data['errorsCount'], 'l\'import est barré');

	}

	/**
	 * Une virgule décimale non protégée décale la ligne sans rien remplir après l'en-tête quand le dérogatoire est vide :
	 * 100,50 de valeur résiduelle entrerait pour 100, avec 50 de dérogatoire que personne n'a saisis.
	 */
	public function testDecimalCommaShiftsIntoTheExcess(): void {

		$head = self::HEAD.',excess_amortization';
		$start = '2154,Tracteur,1200.00,L,60,700,L,60,2023-01-01,2023-01-01,';

		$getErrors = fn(array $lines, string $head) => array_column($this->upload($lines, $head)['import'] ?? [], 'errors');

		$this->assertEquals([['extraCells']], $getErrors([$start.'100,50,'], $head), 'la ligne décalée est refusée');
		$this->assertEquals([[], []], $getErrors([$start.'100.50,', $start.'"100,50",'], $head), 'la même valeur lisible est acceptée');
		$this->assertEquals([[]], $getErrors([$start.'100.50,,'], $head), 'une cellule vide en trop, sans dérogatoire, ne dit rien');

		$this->assertEquals([['extraCells']], $getErrors([$start.'100,50,,'], $head.','), 'la ligne décalée l\'est aussi sous un séparateur final');

	}

	/** Un séparateur final sur toutes les lignes, en-tête compris, ne change rien à la lecture, dérogatoire donné ou non. */
	public function testTrailingSeparatorOnEveryLine(): void {

		$start = '2154,Tracteur,1200.00,L,60,0,L,60,2026-06-23,2026-06-23,100.50';

		foreach([
			'sans dérogatoire' => [self::HEAD.',', $start.','],
			'plusieurs séparateurs' => [self::HEAD.',,,', $start.',,,'],
			'colonne du dérogatoire' => [self::HEAD.',excess_amortization,', $start.',0,'],
		] as $label => [$head, $line]) {

			$import = $this->upload([$line], $head)['import'] ?? [];

			$this->assertEquals([[]], array_column($import, 'errors'), $label.' : la ligne est lue sans erreur');
			$this->assertEquals([100.5], array_column($import, 'residualValue'), $label.' : avec sa valeur');

		}

		$this->assertEquals([['extraCells']], array_column($this->upload([$start.',oubli'], self::HEAD.',')['import'] ?? [], 'errors'), 'une valeur sous une colonne sans titre reste refusée');

	}

	/** Lire le premier exercice trie une copie : la liste mémorisée reste du plus récent au plus ancien. */
	public function testFirstFinancialYearLeavesTheListSorted(): void {

		$getStartDates = fn() => \financialYear\FinancialYearLib::getAll()->getColumn('startDate');

		$startDates = $getStartDates();

		$this->assertTrue(count($startDates) > 1, 'plusieurs exercices');

		AssetLib::getStartedBeforeFirstFinancialYear();
		$this->assertEquals($startDates, $getStartDates(), 'après la lecture des fiches commencées avant');

		$this->upload(['2154,Tracteur,1200.00,L,60,0,L,60,2026-06-23,2026-06-23,0']);
		new Asset(['startDate' => '2026-06-23', 'economicDuration' => 60, 'economicMode' => Asset::LINEAR, 'status' => Asset::ONGOING])
			->build(['startDate', 'economicMode', 'economicDuration', 'resumeDate'], ['startDate' => '2026-06-23', 'economicMode' => Asset::LINEAR, 'economicDuration' => 60, 'economicDurationScale' => 'month', 'resumeDate' => NULL]);
		$this->assertEquals($startDates, $getStartDates(), 'après la saisie d\'une fiche');

	}

}
?>
