<?php
namespace selling;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La composition d'un panier propose de repartir de celles qui entourent sa date. La liste est celle de la dernière date
 * choisie, quel que soit l'ordre des réponses, et celle d'un panier quitté ne s'affiche pas sur le suivant.
 *
 * Sans base, et sur un formulaire réduit à la date et à cette liste, celui du produit partant du panier et de ses produits.
 *
 * Lancement : dev/test package=selling file=CompositionDateLatest
 */
class CompositionDateLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testListIsTheOneOfTheLastDate(): void {

		$this->assertEquals([['2027-01-10', '2027-01-17'], 'Composition du 17 janvier'], $this->play('
			type(get(`[name="deliveredAt"]`), "2027-01-10");
			type(get(`[name="deliveredAt"]`), "2027-01-17");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("deliveredAt")), getList()];
		'), 'la liste du 10 janvier, arrivée après, ne remplace pas celle du 17');

	}

	public function testListStaysWithItsBasket(): void {

		$this->assertEquals(['Aucune composition'], $this->play('
			type(get(`[name="deliveredAt"]`), "2027-01-10");
			open(screens.create);
			await answer(0, answers.first);
			return [getList()];
		'), 'la liste d\'un panier quitté ne s\'affiche pas sur celui ouvert depuis');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = '<div id="panel-sale-create">';
			$h .= $form->openAjax('/selling/sale:doCreate', ['id' => 'sale-create']);
				$h .= $form->hidden('structure', PHP_INT_MAX);
				$h .= $form->hidden('compositionOf', PHP_INT_MAX);
				$h .= $form->date('deliveredAt', '2027-01-03');
				$h .= '<div data-composition-restart>Aucune composition</div>';
			$h .= $form->close();
		$h .= '</div>';

		$getAnswer = fn(string $list): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('[data-composition-restart]')->innerHtml($list));

		return $this->playScreen(
			['commercialisation/selling/static/js/composition.js'],
			['create' => $h],
			['first' => $getAnswer('Composition du 10 janvier'), 'last' => $getAnswer('Composition du 17 janvier')],
			'
				const getList = () => get("[data-composition-restart]").textContent;

				open(screens.create);
			'.$scenario
		);

	}

}
?>
