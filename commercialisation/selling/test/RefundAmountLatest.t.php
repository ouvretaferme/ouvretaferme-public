<?php
namespace selling;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le bouton « Rembourser » porte le montant que le serveur calcule sur les articles choisis. Il s'ouvre sur celui du
 * dernier choix et sur aucun autre, quel que soit l'ordre des réponses.
 *
 * Sans base, et sur un formulaire réduit à une quantité et une remise, celui du produit partant de la vente et de ses
 * articles.
 *
 * Lancement : dev/test package=selling file=RefundAmountLatest
 */
class RefundAmountLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testAmountIsTheOneOfTheLastQuantity(): void {

		$this->assertEquals([['2', '3'], [FALSE, '30', 'Rembourser 30 €']], $this->play('
			type(get(`[name="quantity"]`), 2);
			await wait(300);
			type(get(`[name="quantity"]`), 3);
			await wait(300);
			await answer(1, answers.three);
			await answer(0, answers.two);
			return [requests.map(({body}) => body.get("quantity")), getButton()];
		'), 'le montant de deux articles, arrivé après, ne remplace pas celui de trois');

	}

	public function testButtonWaitsForTheLastAmount(): void {

		$this->assertEquals([[TRUE, '', 'Rembourser'], [FALSE, '30', 'Rembourser 30 €']], $this->play('
			type(get(`[name="quantity"]`), 2);
			await wait(300);
			type(get(`[name="quantity"]`), 3);
			await answer(0, answers.two);
			const waiting = getButton();
			await wait(300);
			await answer(1, answers.three);
			return [waiting, getButton()];
		'), 'une quantité tapée ferme le bouton jusqu\'à son montant, même quand celui d\'avant arrive entre-temps');

	}

	public function testButtonClosesAsSoonAsAQuantityIsTyped(): void {

		$this->assertEquals([[FALSE, '20', 'Rembourser 20 €'], TRUE], $this->play('
			type(get(`[name="quantity"]`), 2);
			await wait(300);
			await answer(0, answers.two);
			const opened = getButton();
			type(get(`[name="quantity"]`), 3);
			return [opened, get("[data-refund-submit]").disabled];
		'), 'le montant de deux articles ne se rembourse plus dès la frappe de trois');

	}

	/** La croix d'une remise vide son prix sans émettre d'événement (`PriceInitial.hide()`). */
	public function testDiscountRemovedMeanwhileIsNotAsked(): void {

		$this->assertEquals([['2', '']], $this->play('
			type(get(`[name="quantity"]`), 2);
			await wait(100);
			get(`[name="discount"]`).value = "";
			await wait(200);
			return requests.map(({body}) => [body.get("quantity"), body.get("discount")]);
		'), 'une remise retirée juste après la quantité ne compte plus dans le montant demandé');

	}

	/** Le halo d'un envoi refusé prend tout bouton du bloc que le refus marque (`.form-error [type="submit"]`, form.css). */
	public function testRefusalKeepsTheButtonClosed(): void {

		$this->assertEquals(['button' => [TRUE, '', 'Rembourser'], 'marked' => FALSE], $this->play('
			type(get(`[name="quantity"]`), 2);
			await wait(300);
			await answer(0, answers.refused);
			return {button: getButton(), marked: get(".form-error").querySelector("[data-refund-submit]") !== null};
		'), 'sans montant accepté, rien ne se rembourse, et le bouton ne se montre pas comme après un envoi refusé');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/prestataire/refund:doRefund', ['data-refund-amount' => '/prestataire/refund:refundAmount']);
			$h .= '<div class="panel-body">'.$form->hidden('amount', '').$form->number('quantity', 1).$form->number('discount', 5).'</div>';
			$h .= '<div class="panel-footer">'.$form->submit('Rembourser', ['data-refund-submit' => '', 'disabled' => TRUE]).'</div>';
		$h .= $form->close();

		$getAnswer = fn(int $amount): array => ['amount' => $amount, 'label' => 'Rembourser '.$amount.' €', 'confirm' => 'Rembourser '.$amount.' € ?'];

		$fw = new \FailWatch();
		Sale::fail('productsList.creditNoteEmpty');

		return $this->playScreen(
			['commercialisation/selling/static/js/sale.js'],
			['refund' => $h],
			['two' => $getAnswer(20), 'three' => $getAnswer(30), 'refused' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors($fw))],
			'
				const getButton = () => {
					const submit = get("[data-refund-submit]");
					return [submit.disabled, get(`[name="amount"]`).value, submit.textContent];
				};

				open(screens.refund);
			'.$scenario
		);

	}

}
?>
