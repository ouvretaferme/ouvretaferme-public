<?php
namespace selling;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Une vente qui remplace un panier par ses articles dit ce qu'il contient à la date choisie. Ce texte est celui de la
 * dernière date, quel que soit l'ordre des réponses, et celui d'un panier quitté ne s'affiche pas sur le suivant.
 *
 * Sans base, et sur un formulaire réduit à la date et au client, celui du produit partant du panier et de ses prix. La case
 * et son texte passent par l'interface.
 *
 * Lancement : dev/test package=selling file=BasketReplacementLatest
 */
class BasketReplacementLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testContentIsTheOneOfTheLastDate(): void {

		$this->assertEquals([['2027-01-10', '2027-01-17'], TRUE], $this->play('
			type(get(`[name="deliveredAt"]`), "2027-01-10");
			type(get(`[name="deliveredAt"]`), "2027-01-17");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("deliveredAt")), getText().includes("17/01/2027")];
		'), 'le contenu du 10 janvier, arrivé après, ne remplace pas celui du 17');

	}

	public function testContentStaysWithItsBasket(): void {

		$this->assertEquals([''], $this->play('
			type(get(`[name="deliveredAt"]`), "2027-01-10");
			open(screens.create);
			await answer(0, answers.first);
			return [getText()];
		'), 'le contenu d\'un panier quitté ne s\'affiche pas sur celui ouvert depuis');

	}

	public function testContentIsDroppedOnceNoCustomerIsLeft(): void {

		$this->assertEquals([1, ''], $this->play('
			type(get(`[name="deliveredAt"]`), "2027-01-10");
			get(`[name="customers[]"]`).remove();
			emit(get("#sale-create"), "autocompleteUpdate");
			await answer(0, answers.first);
			return [requests.length, getText()];
		'), 'le contenu demandé pour un client retiré depuis ne s\'affiche pas');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = '<div id="panel-sale-create">';
			$h .= $form->openAjax('/selling/sale:doCreate', ['id' => 'sale-create']);
				$h .= $form->hidden('structure', PHP_INT_MAX);
				$h .= $form->hidden('basket', PHP_INT_MAX);
				$h .= $form->hidden('customers[]', PHP_INT_MAX);
				$h .= $form->date('deliveredAt', '2027-01-03');
				$h .= '<div id="sale-basket-replacement">'.$form->checkbox('basketReplace', 1).'<p class="sale-basket-replacement-value"></p></div>';
			$h .= $form->close();
		$h .= '</div>';

		$getAnswer = fn(string $date): array => $this->getScreenAnswer('selling/sale', 'getBasketReplacement', ['replacement' => NULL, 'date' => $date, 'customers' => 1, 'checked' => TRUE]);

		return $this->playScreen(
			['main/main/static/js/keypad.js', 'commercialisation/selling/static/js/keypad.js', 'commercialisation/selling/static/js/stall.js'],
			['create' => $h],
			['first' => $getAnswer('2027-01-10'), 'last' => $getAnswer('2027-01-17')],
			'
				const getText = () => get(".sale-basket-replacement-value").textContent;

				open(screens.create);
			'.$scenario
		);

	}

}
?>
