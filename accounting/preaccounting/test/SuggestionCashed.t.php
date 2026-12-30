<?php
namespace preaccounting;

/**
 * Ce que la page des rapprochements annonce déclarer à la plateforme agréée : le règlement d'une facture émise par sa
 * connexion, tant qu'il n'est pas déjà déclaré. Connexion expirée, la page le dit, et demande de se reconnecter à qui
 * administre la structure.
 *
 * Aucune écriture : les propositions sont construites, et la plateforme est une déclaration du test.
 *
 * Lancement : dev/test package=preaccounting file=SuggestionCashed
 */
class SuggestionCashedTest extends \account\AccountingTest {

	const PARTNER = 990000001;

	public function setUp(): void {

		parent::setUp();

		$operations = array_fill_keys(\invoicing\PlatformLib::OPERATIONS, fn() => NULL);
		$operations['isConnectedPartner'] = fn(int $partner): bool => ($partner === self::PARTNER);

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	public function tearDown(): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

	}

	public function testOnlyAPaymentNotYetDeclaredIsAnnounced(): void {

		$eInvoicing = $this->getInvoicing(\invoicing\Invoicing::OUT, self::PARTNER);

		foreach([
			'facture sans règlement' => [Suggestion::INVOICING, $eInvoicing, new \payment\Payment(), TRUE],
			'règlement noté à la main, pas encore déclaré' => [Suggestion::INVOICING, $eInvoicing, new \payment\Payment(['id' => 1, 'partnerId' => NULL]), TRUE],
			'règlement déjà déclaré' => [Suggestion::INVOICING, $eInvoicing, new \payment\Payment(['id' => 1, 'partnerId' => 970000001]), FALSE],
			'facture reçue' => [Suggestion::INVOICING, $this->getInvoicing(\invoicing\Invoicing::IN, self::PARTNER), new \payment\Payment(), FALSE],
			'autofacture émise, que la structure paie' => [Suggestion::INVOICING, $this->getInvoicing(\invoicing\Invoicing::OUT, self::PARTNER, 389), new \payment\Payment(), FALSE],
			'autofacture reçue, que la structure encaisse' => [Suggestion::INVOICING, $this->getInvoicing(\invoicing\Invoicing::IN, self::PARTNER, 389), new \payment\Payment(), FALSE],
			'facture d\'une autre connexion' => [Suggestion::INVOICING, $this->getInvoicing(\invoicing\Invoicing::OUT, self::PARTNER + 1), new \payment\Payment(), FALSE],
			'facture de vente sans facture électronique' => [Suggestion::INVOICE, new \invoicing\Invoicing(), new \payment\Payment(), FALSE],
		] as $case => [$source, $eInvoicingCase, $ePayment, $expected]) {

			$eSuggestion = new Suggestion(['source' => $source, 'invoicing' => $eInvoicingCase, 'payment' => $ePayment]);

			$this->assertEquals($expected, $eSuggestion->acceptCashed(), $case);

		}

	}

	public function testAnExpiredConnectionIsSaidBeforeReconciling(): void {

		$settings = 'href="'.\structure\StructureUi::urlSettingsInvoicing($this->eStructure).'"';

		foreach([[2, TRUE, TRUE], [2, FALSE, FALSE], [0, TRUE, FALSE]] as [$nInvoicing, $isConnectionExpired, $expected]) {

			foreach(['administre la structure' => TRUE, 'ne l\'administre pas' => FALSE] as $reader => $canManage) {

				$h = new ReconciliateUi()->list($this->createReader($canManage), new \Collection(), new \Collection(), $nInvoicing, $isConnectionExpired);

				$this->assertEquals([$expected, $expected and $canManage], [str_contains($h, 'util-block-warning'), str_contains($h, $settings)], $nInvoicing.' facture électronique, connexion '.($isConnectionExpired ? 'expirée' : 'valide').', qui '.$reader);

			}

		}

	}

	/** Sans Lib : le droit de la personne connectée, que le décor pose lui-même. */
	private function createReader(bool $canManage): \structure\Structure {

		$eStructure = new class($this->eStructure->getArrayCopy()) extends \structure\Structure {

			public static bool $canManage = FALSE;

			public function canManage(): bool {
				return self::$canManage;
			}

		};

		$eStructure::$canManage = $canManage;

		return $eStructure;

	}

	private function getInvoicing(string $direction, int $partner, int $type = 380): \invoicing\Invoicing {

		return new \invoicing\Invoicing([
			'id' => 1,
			'direction' => $direction,
			'type' => $type,
			'partner' => $partner,
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
		]);

	}

}
?>
