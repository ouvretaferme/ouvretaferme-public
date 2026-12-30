<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/ErrorLogFixture.php';

/**
 * La référence signée d'une commande (`SaleLib::getReference()`) ouvre la commande à qui la tient, sans compte et sans
 * expirer. Chaque écran et chaque geste de la commande la reçoit dans son adresse, et le journal des erreurs garde
 * trente jours (`DevSetting::ERROR_KEEP`) l'adresse, la provenance et les paramètres d'une requête qui échoue : il garde
 * le numéro de la commande, jamais sa signature.
 *
 * Chaque route est rejouée sur une boutique qui n'existe pas, et le test relit la ligne que ce refus laisse au journal.
 *
 * La provenance d'une page ouverte depuis la commande, et la référence encodée dans l'adresse d'une autre page, sont
 * éprouvées par `dev\ErrorSecretTest`.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=shop file=ReferenceHidden
 */
class ReferenceHiddenTest extends \dev\TransactionTest {

	use \structure\ErrorLogFixture;

	/** Ce qui suit `/shop/public/{fqn}/{date}/` sur une route qui lit la référence. */
	private const ROUTES = [
		'panier' => 'GET',
		'paiement' => 'GET',
		'carte' => 'GET',
		'confirmation' => 'GET',
		':doCreatePayment' => 'POST',
		':doSharedCardSetup' => 'POST',
		':doSharedCardCharge' => 'POST',
		':doUpdatePayment' => 'POST',
		':doUpdateSale' => 'POST',
		':doCancelCustomer' => 'POST',
	];

	protected function getTransactionModel(): \ModuleModel {
		return \dev\Error::model();
	}

	public function testTheSignatureOfAnOrderIsNotKept(): void {

		$reference = SaleLib::getReference(new \selling\Sale(['id' => 999999999]));

		foreach(self::ROUTES as $route => $method) {
			$this->assertSignatureHiddenFromLog('/shop/public/zz-absente/1/'.$route, $method, 'reference', $reference);
		}

	}

}
?>
