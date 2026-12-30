<?php
namespace payment;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * « Recharger ma cagnotte » au téléphone et au bureau. Le téléphone ne redit pas le titre du panneau au-dessus du montant,
 * sauf quand la structure impose le montant, qui ne se lit que là ; un libellé y nomme le montant à saisir. Le bureau ne
 * change pas.
 *
 * Le rendu à 360 px se juge dans Chrome.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=PhonePaymentForms
 */
class PhonePaymentFormsTest extends \catalog\CatalogFixtureTest {

	use \main\PhoneFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new WalletModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// La transaction annulée n'efface pas la configuration gardée en mémoire
		\selling\ConfigurationLib::forgetAll();

	}

	public function testRefillSaysItsTitleOnce(): void {

		$panel = $this->getRefill(10, 200, 50);

		$this->assertEquals('Recharger ma cagnotte', $panel->title);

		$phone = $this->getPhoneDocument($panel->body);
		$desktop = $this->getDesktopDocument($panel->body);

		$this->assertEquals(['', 'Recharger ma cagnotte'], [
			$this->getPhoneText($phone->querySelector('h2')),
			$this->getPhoneText($desktop->querySelector('h2')),
		], 'le titre du panneau n\'est redit qu\'au bureau');

		$credited = 'Votre cagnotte sera créditée immédiatement après le règlement.';

		$this->assertEquals([$credited, 'Vous pouvez recharger votre cagnotte chez votre producteur avec un paiement sécurisé par carte bancaire.'.$credited], [
			$this->getPhoneText($phone->querySelector('p')),
			$this->getPhoneText($desktop->querySelector('p')),
		], 'le téléphone garde ce qui suit le règlement');

		$this->assertEquals([['number', '50', '10', '200']], $this->getAmounts($phone), 'le montant proposé et ses bornes restent au téléphone');
		$this->assertEquals(['Montant de la recharge', ''], [$this->getAmountLabel($phone), $this->getAmountLabel($desktop)], 'au téléphone, le montant a son libellé');

	}

	/** Le bureau garde le groupe du montant d'avant la reprise pour le téléphone : ses éléments, leurs classes et leurs textes. */
	public function testDesktopRefillIsUnchanged(): void {

		$group = $this->getDesktopDocument($this->getRefill(10, 200, 50)->body)->querySelector('input[name="amount"]')->closest('.form-group');

		// Sans effet au bureau : le titre que le téléphone cache
		$group->querySelector('h2')->classList->remove('hide-sm-down');

		$this->assertEquals([
			'div form-group',
			'div form-control-label',
			'div form-control-field',
			'div util-block-optional',
			'h2',
			'div wallet-refill-field',
			'div input-group input-group-lg',
			'span input-group-addon',
			'input form-control form-number',
			'span input-group-unit',
			'button btn btn-primary btn-lg',
		], array_map(
			fn(\Dom\Element $element) => trim(strtolower($element->tagName).' '.implode(' ', iterator_to_array($element->classList))),
			[$group, ...iterator_to_array($group->querySelectorAll('*'))]
		));
		$this->assertEquals('Recharger ma cagnotte+€Paiement sécurisé par carte bancaire', $this->getPhoneText($group));

	}

	/** Un montant imposé n'a pas de champ : son titre est le seul endroit où le client le lit avant de payer. */
	public function testFixedRefillKeepsItsAmount(): void {

		$phone = $this->getPhoneDocument($this->getRefill(30, 30, 30)->body);

		$this->assertEquals('Recharger ma cagnotte de '.$this->getPhoneText($this->getServedDocument('<p>'.\util\TextUi::money(30).'</p>')->querySelector('p')), $this->getPhoneText($phone->querySelector('h2')));
		$this->assertEquals([['hidden', '30', NULL, NULL]], $this->getAmounts($phone));
		$this->assertEquals('', $this->getAmountLabel($phone), 'aucun libellé sans champ à remplir');

	}

	private function getRefill(int $min, int $max, int $default): \Panel {

		foreach(['walletOnlineMin' => $min, 'walletOnlineMax' => $max, 'walletOnlineDefault' => $default] as $property => $value) {
			\selling\ConfigurationLib::updateProperty($this->eStructure, $property, $value);
		}

		$eCustomer = $this->getCustomer();
		WalletLib::enable($eCustomer, 12.5);

		return new WalletUi()->refill(\selling\CustomerLib::getById($eCustomer['id']));

	}

	/** Le libellé relié au champ du montant, vide sans lui. */
	private function getAmountLabel(\Dom\HTMLDocument $document): string {

		$id = $document->querySelector('input[name="amount"]')->getAttribute('id') ?? '';

		return $this->getPhoneText($document->querySelector('label[for="'.$id.'"]'));

	}

	/** Chaque champ qui envoie un montant : son type, sa valeur et ses bornes. */
	private function getAmounts(\Dom\HTMLDocument $document): array {
		return array_map(
			fn(\Dom\Element $input) => array_map($input->getAttribute(...), ['type', 'value', 'min', 'max']),
			iterator_to_array($document->querySelectorAll('input[name="amount"]'))
		);
	}

}
?>
