<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Qui inscrit un adhérent apprend au choix que son adhésion n'est pas réglée. Le refus est celui de l'adhérent choisi en
 * dernier, quel que soit l'ordre des réponses, et aucun ne s'affiche une fois le champ vidé.
 *
 * Sans base, et sur un formulaire réduit au champ de l'adhérent, celui du produit partant du contrat et de ses dates.
 *
 * Lancement : dev/test package=amap file=SubscriptionCustomerLatest
 */
class SubscriptionCustomerLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testRefusalOfAnEarlierCustomerIsDropped(): void {

		$this->assertEquals([['1', '2'], FALSE], $this->play('
			chooseCustomer("1");
			chooseCustomer("2");
			await answer(1, []);
			await answer(0, answers.refused);
			return [requests.map(({body}) => body.get("customer")), isRefused()];
		'), 'le refus d\'un premier adhérent, arrivé après, ne s\'affiche pas sous le second, qui a réglé');

	}

	public function testRefusalOfTheLastCustomerIsShown(): void {

		$this->assertEquals([TRUE], $this->play('
			chooseCustomer("2");
			chooseCustomer("1");
			await answer(1, answers.refused);
			await answer(0, []);
			return [isRefused()];
		'), 'le refus de l\'adhérent choisi en dernier s\'affiche');

	}

	public function testRefusalIsDroppedOnceTheCustomerIsCleared(): void {

		$this->assertEquals([1, FALSE], $this->play('
			chooseCustomer("1");
			chooseCustomer("");
			await answer(0, answers.refused);
			return [requests.length, isRefused()];
		'), 'le refus de l\'adhérent retiré ne s\'affiche pas sous un champ vide');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/subscription:doCreate', ['id' => 'subscription-form']);
			$h .= $form->hidden('customer', NULL, ['data-autocomplete-field' => 'customer']);
		$h .= $form->close();

		$fw = new \FailWatch();
		Subscription::fail('customer.check');

		return $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['create' => $h],
			['refused' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors($fw))],
			'
				const chooseCustomer = customer => {
					get(`[name="customer"]`).value = customer;
					get(`[name="customer"]`).dispatchEvent(new CustomEvent("autocompleteSelect", {bubbles: true, detail: {value: customer}}));
				};
				const isRefused = () => get("#subscription-form").classList.contains("form-error");
				open(screens.create);
				'.$scenario
		);

	}

}
?>
