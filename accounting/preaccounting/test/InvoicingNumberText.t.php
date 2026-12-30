<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le numéro d'une facture électronique tel que son émetteur l'a écrit, dans les textes que la précomptabilité enregistre
 * et exporte.
 *
 * Le numéro d'une facture reçue est un texte libre. Le libellé d'un règlement (« Facture d'achat … ») prenait le nom fait
 * pour l'écran, où le numéro est échappé : « A&B » entrait « A&amp;B » au journal, au cahier de caisse et dans le fichier
 * du cabinet, et l'écran l'échappait une seconde fois. Trois voies écrivent ce libellé :
 * - l'import d'un règlement rapproché d'une opération bancaire (`FecPaymentLib::generate()`) ;
 * - la ligne de caisse que pose l'import d'un règlement au cahier (`\cash\SuggestionLib::import()`), que l'export relit ;
 * - une ligne de caisse dont le libellé a été effacé, que l'export nomme par sa facture (`FecCashLib`).
 *
 * Lancement : dev/test package=preaccounting file=InvoicingNumberText
 */
class InvoicingNumberTextTest extends FecFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Un numéro que le HTML écrirait autrement. */
	private const NUMBER = 'A&B d\'avril <i>"7"</i> ';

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

	public function testEachRegimeTheBankPaymentCarriesTheNumberAsWritten(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->setCase($accountingMode, $hasVat);

			$eInvoicing = $this->createInvoicingNumbered();
			$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 120.0, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 120.0, 'Règlement du décor'));

			$this->setAdminOnline();

			ImportLib::do($this->getStructureAccounting(), 'invoicing', substr(\Clock::date(), 0, 7).'-01', $this->getRegister(), \invoicing\Invoicing::IN);

			$hash = \payment\Payment::model()->select(['accountingHash'])->whereId($ePayment['id'])->get()['accountingHash'];

			if($this->assertTrue($hash !== NULL, $label.' : le règlement s\'importe') === FALSE) {
				return;
			}

			$descriptions = \journal\Operation::model()
				->whereHash($hash)
				->getColumn('description');

			$this->assertTrue(in_array('Facture d\'achat '.$eInvoicing['number'], $descriptions, TRUE), $label.' : l\'écriture porte le numéro tel qu\'il est écrit, lu : '.join(' / ', $descriptions));
			$this->assertEquals([], $this->getEncoded($descriptions), $label.' : aucune écriture ne porte d\'entité HTML');

		});

	}

	public function testEachRegimeTheRegisterLineCarriesTheNumberAsWritten(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			// Une structure non assujettie n'importe pas une facture reçue au cahier
			if($hasVat === FALSE) {
				return;
			}

			$label = $this->setCase($accountingMode, $hasVat);

			$eInvoicing = $this->createInvoicingNumbered();
			$eCash = $this->settleInRegister($eInvoicing);
			$expected = 'Facture d\'achat '.$eInvoicing['number'];

			$this->assertEquals($expected, $eCash['description'], $label.' : la ligne de caisse porte le numéro tel qu\'il est écrit');

			$lines = array_filter($this->download(), fn(array $line) => $line[FecLib::FEC_COLUMN_DESCRIPTION] === $expected);

			$this->assertTrue(count($lines) > 0, $label.' : le fichier exporté aussi');

		});

	}

	public function testEachRegimeTheRegisterLineWithoutLabelTakesTheNumberAsWritten(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			$label = $this->setCase($accountingMode, $hasVat);

			$eInvoicing = $this->createInvoicingNumbered();

			$eCash = $this->settleInRegister($eInvoicing);
			$expected = 'Facture d\'achat '.$eInvoicing['number'];

			\cash\Cash::model()->update($eCash, ['description' => NULL]);

			$lines = array_filter($this->download(), fn(array $line) => $line[FecLib::FEC_COLUMN_DESCRIPTION] === $expected);

			$this->assertTrue(count($lines) > 0, $label.' : le fichier nomme la ligne par sa facture, numéro tel qu\'il est écrit');

		});

	}

	/** Les écrans gardent le nom échappé, et un numéro absent garde ses mots. */
	public function testTheScreenNameStaysEscaped(): void {

		$getInvoicing = fn(?string $number) => new \invoicing\Invoicing(['number' => $number, 'type' => 380, 'profile' => \invoicing\Invoicing::FINAL, 'direction' => \invoicing\Invoicing::IN]);

		$this->assertEquals('Facture d\'achat '.encode(self::NUMBER), \invoicing\InvoicingUi::getName($getInvoicing(self::NUMBER)));
		$this->assertEquals('Facture d\'achat '.self::NUMBER, \invoicing\InvoicingUi::getText($getInvoicing(self::NUMBER)));
		$this->assertEquals(\invoicing\InvoicingUi::getName($getInvoicing(NULL)), \invoicing\InvoicingUi::getText($getInvoicing(NULL)), 'sans numéro, les deux noms sont le même');

	}

	private function createInvoicingNumbered(): \invoicing\Invoicing {
		return $this->createInvoicingIn(120.0, 20.0, ['number' => self::NUMBER.uniqid()]);
	}

	/** @return \cash\Cash La ligne que le règlement en espèces de la facture pose au cahier, validée */
	private function settleInRegister(\invoicing\Invoicing $eInvoicing): \cash\Cash {

		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 120.0, new \bank\Cashflow(), [
			'method' => $this->getMethod(),
			'methodName' => $this->getMethod()['name'],
		]);

		$this->setAdminOnline();

		\cash\SuggestionLib::import($eRegister, \cash\Cash::INVOICING, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		return $this->getCashForFec(\cash\Cash::model()->wherePayment($ePayment)->getValue('id'));

	}

	/** Les lignes du .txt téléchargé par la page de l'export. */
	private function download(): array {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

		$action = $this->replayPage('preaccounting/index', 'fec', 'GET', $eUser, [
			'structure' => (string)static::STRUCTURE,
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'from' => \Clock::date(),
			'to' => \Clock::date(),
			'format' => 'txt',
		]);

		if($this->assertTrue($action instanceof \DataAction, 'le fichier se télécharge ('.$this->describeThrown($action).')') === FALSE) {
			return [];
		}

		return array_map(fn(string $line) => explode('|', $line), explode("\n", $action->get()));

	}

	private function getEncoded(array $texts): array {
		return array_values(array_filter($texts, fn(?string $text) => preg_match('/&(amp|quot|#039|lt|gt);/', $text ?? '') === 1));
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

}
?>
