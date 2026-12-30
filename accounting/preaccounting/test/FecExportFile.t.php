<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le fichier que la précomptabilité remet à un cabinet, téléchargé par sa page (`preaccounting/index:fec`).
 *
 * - Une cagnotte porte le nom du client tel qu'il est écrit sur sa fiche, dans le fichier comme dans l'écriture importée :
 *   l'échappement se fait à l'affichage, et l'aperçu de l'onglet Export le fait.
 * - Au format .txt, un texte qui porte le séparateur, une tabulation ou un saut de ligne ne décale aucune zone et ne
 *   coupe aucune ligne. Le CSV, qui met ces textes entre guillemets, les garde.
 * - Sans format, ou sous un format inconnu, c'est le CSV qui part.
 *
 * Le nettoyage lui-même est celui du FEC de l'exercice (`\financialYear\FecLib::formatFecData()`).
 *
 * Lancement : dev/test package=preaccounting file=FecExportFile
 */
class FecExportFileTest extends FecFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Le nombre de zones d'une ligne : les dix-huit du FEC et les trois de la comptabilité de trésorerie. */
	private const ZONES = 21;

	/** Un nom que le HTML écrirait autrement. */
	private const CUSTOMER = 'L\'Épi & Co <i>"bio"</i>';

	/** L'assujettissement de la structure avant le cas, que la transaction ne rend pas à sa mémoire. */
	private bool $hasVat;

	public function setUp(): void {

		parent::setUp();

		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;

	}

	public function testEachRegimeTheWalletCarriesTheCustomerNameAsWritten(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->setCase($accountingMode, $hasVat);

			$name = self::CUSTOMER.' '.uniqid();
			$eWallet = $this->createWallet($name);

			// Au livre des recettes, la pièce ne porte que la recette
			$count = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => 2,
				\financialYear\FinancialYear::CASH_RECEIPTS => 1,
			};

			$expected = \payment\WalletUi::getText(\payment\Wallet::IN_PAYMENT).' - '.$name;

			foreach(['csv', 'txt'] as $format) {

				$lines = $this->getLinesByDescription($this->download(['format' => $format]), $expected);

				$this->assertEquals($count, count($lines), $label.' / '.$format.' : les écritures de la cagnotte portent le nom tel qu\'il est écrit');
				$this->assertEquals(array_fill(0, $count, $expected), array_column($lines, FecLib::FEC_COLUMN_DOCUMENT), $label.' / '.$format.' : sa pièce aussi');

			}

			$this->setAdminOnline();

			ImportLib::do($this->getStructureAccounting(), 'wallet', substr(\Clock::date(), 0, 7).'-01', $this->getRegister());

			$hash = \payment\Wallet::model()->select(['accountingHash'])->whereId($eWallet['id'])->get()['accountingHash'];

			$this->assertTrue($hash !== NULL, $label.' : la cagnotte s\'importe');

			$descriptions = \journal\Operation::model()
				->whereHash($hash)
				->getColumn('description');

			$this->assertEquals(array_fill(0, $count, $expected), $descriptions, $label.' : l\'écriture importée porte le nom tel qu\'il est écrit');

		});

	}

	public function testThePreviewEscapesTheWalletLabel(): void {

		// L'onglet ne s'ouvre qu'à une structure qui vend ou qui tient un cahier
		$this->createCashLine('Recette du décor');
		$this->createWallet(self::CUSTOMER);

		$data = $this->replay('index', ['tab' => 'export']);

		if($this->assertTrue($data instanceof \ViewAction, 'l\'onglet Export s\'ouvre ('.$this->describeThrown($data).')') === FALSE) {
			return;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($data);

		$html = new PreaccountingUi()->list($data->eStructure, $data->operations, $data->cInvoice, $data->cWallet);

		$this->assertTrue(str_contains($html, ' - '.encode(self::CUSTOMER).'</a>'), 'le nom, échappé une fois, est le texte du lien vers le client');
		$this->assertFalse(str_contains($html, '<i>'), 'le nom ne pose aucune balise');

	}

	public function testEachRegimeTheTextFileKeepsItsZones(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->setCase($accountingMode, $hasVat);

			$description = 'Apport | caisse'."\r\n".'suite'."\t".'fin '.uniqid();
			$cleaned = str_replace(['|', "\r", "\n", "\t"], ' ', $description);

			$this->createCashLine($description);
			$this->createWallet('Nom | coupé'."\n".'en deux');

			$csv = $this->download(['format' => 'csv']);
			$txt = $this->download(['format' => 'txt']);

			$this->assertTrue(count($csv) > 4, $label.' : le fichier porte l\'en-tête, la ligne de caisse et la cagnotte');
			$this->assertEquals(count($csv), count($txt), $label.' : autant de lignes au .txt qu\'au CSV');
			$this->assertEquals([self::ZONES], array_values(array_unique(array_map(count(...), $txt))), $label.' : chaque ligne du .txt a ses vingt et une zones');

			$linesCsv = $this->getLinesByDescription($csv, $description);
			$linesTxt = $this->getLinesByDescription($txt, $cleaned);

			$this->assertEquals(2, count($linesCsv), $label.' : le CSV garde le libellé entier');
			$this->assertEquals(2, count($linesTxt), $label.' : le .txt met une espace à la place de chaque caractère retiré');

			foreach([FecLib::FEC_COLUMN_ACCOUNT_LABEL, FecLib::FEC_COLUMN_DEBIT, FecLib::FEC_COLUMN_CREDIT] as $column) {
				$this->assertEquals(array_column($linesCsv, $column), array_column($linesTxt, $column), $label.' : la zone '.$column.' est à sa place');
			}

			$this->assertEquals(['30', '30'], array_values(array_filter(array_merge(array_column($linesTxt, FecLib::FEC_COLUMN_DEBIT), array_column($linesTxt, FecLib::FEC_COLUMN_CREDIT)), fn(string $amount) => $amount !== '0')), $label.' : les 30 € sont au débit et au crédit');

		});

	}

	public function testTheDefaultFormatIsCsv(): void {

		foreach([
			'sans format' => [[], \CsvAction::class],
			'format vide' => [['format' => ''], \CsvAction::class],
			'format inconnu' => [['format' => 'xml'], \CsvAction::class],
			'format csv' => [['format' => 'csv'], \CsvAction::class],
			'format txt' => [['format' => 'txt'], \DataAction::class],
		] as $label => [$input, $class]) {

			$action = $this->replay('fec', $input);

			$this->assertEquals($class, get_class($action), $label.' ('.$this->describeThrown($action).')');

		}

	}

	/** Une recette du cahier de 30 €, du jour, sans TVA. */
	private function createCashLine(string $description): void {

		$this->createCash(\cash\Cash::OTHER, \cash\Cash::CREDIT, 30.0, [
			'accountNumber' => self::ACCOUNT_SALE,
			'description' => $description,
			'amountExcludingVat' => NULL, 'vat' => NULL, 'vatRate' => NULL, 'hasVat' => FALSE,
		]);

	}

	/** Un versement de 30 € sur la cagnotte du client de ce nom, rapproché d'un crédit bancaire du jour : l'import n'en prend pas d'autre. */
	private function createWallet(string $name): \payment\Wallet {

		$this->setWalletCustomerAccountNumber(\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS);

		$eCustomer = $this->createCustomerWithThirdParty();

		// Sans build() : seul le nom compte, la fiche accepte tout texte
		\selling\Customer::model()->update($eCustomer, ['name' => $name]);

		$eWallet = new \payment\Wallet([
			'customer' => $eCustomer,
			'structure' => $this->getStructureFull(),
			'source' => \payment\Wallet::IN_PAYMENT,
			'amount' => 30.0,
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 30.0, 'Alimentation de cagnotte du décor'),
			'payment' => new \payment\Payment([
				'method' => $this->getMethodTransfer(),
				'paidAt' => \Clock::date(),
			]),
		]);

		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	/** @return string Le régime, pour les messages */
	private function setCase(string $accountingMode, bool $hasVat): string {

		$this->setRegime($accountingMode);

		// Sans build() : il refuse un changement daté non confirmé, que ce décor ne pose pas
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		return $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

	}

	private function replay(string $name, array $input): \Throwable {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

		return $this->replayPage('preaccounting/index', $name, 'GET', $eUser, $input + [
			'structure' => (string)static::STRUCTURE,
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'from' => \Clock::date(),
			'to' => \Clock::date(),
		]);

	}

	/** Les lignes du fichier téléchargé, en-tête comprise, relues comme le ferait un tableur ou un logiciel comptable. */
	private function download(array $input): array {

		$action = $this->replay('fec', $input);

		if($action instanceof \CsvAction) {

			$stream = fopen('php://temp', 'r+');
			fwrite($stream, \util\CsvLib::toCsv(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), ','));
			rewind($stream);

			$lines = [];
			while(($line = fgetcsv($stream, separator: ',', escape: '')) !== FALSE) {
				$lines[] = $line;
			}

			return $lines;

		}

		if($action instanceof \DataAction) {
			return array_map(fn(string $line) => explode('|', $line), explode("\n", $action->get()));
		}

		$this->assertTrue(FALSE, 'le fichier se télécharge ('.$this->describeThrown($action).')');

		return [];

	}

	private function getLinesByDescription(array $lines, string $description): array {
		return array_values(array_filter($lines, fn(array $line) => ($line[FecLib::FEC_COLUMN_DESCRIPTION] ?? NULL) === $description));
	}

}
?>
