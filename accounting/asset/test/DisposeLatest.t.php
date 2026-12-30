<?php
namespace asset;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Céder » calcule la sortie d'une immobilisation à chaque saisie, sans rien écrire. Les écritures montrées sont celles de
 * la dernière saisie quel que soit l'ordre des réponses, et celle d'un calcul d'avant ne remplace pas le prix que l'on tape.
 * Un montant se demande une fois tapé, sauf pendant un calcul, qu'il refait aussitôt : « Enregistrer » ne se rouvre pas sur un
 * taux d'avant.
 *
 * Sans base : le panneau se rend avec la fiche de l'immobilisation, qui la lit. Le formulaire est donc fait à la main, des
 * champs et des zones que lit ce calcul, sauf le taux de TVA et son reversement, que l'interface rend seuls. La réponse
 * n'écrit que le prix, le taux et la table des écritures.
 *
 * Lancement : dev/test package=asset file=DisposeLatest
 */
class DisposeLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testOperationsAreTheOnesOfTheLastValue(): void {

		$this->assertEquals([TRUE], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			type(get(`[name="endedDate"]`), "2026-07-31");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [get("#asset-dispose-table").textContent.includes("600,00")];
		'), 'les écritures du motif, arrivées après, ne remplacent pas celles de la date changée depuis');

	}

	public function testPriceIsAskedOnceItIsTyped(): void {

		$this->assertEquals(['', '950'], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			await answer(0, answers.first);
			["9", "95", "950"].forEach(value => type(get(`[name="amountSold"]`), value));
			await wait(1000);
			return requests.map(({body}) => body.get("amountSold"));
		'), 'après le calcul du motif, le prix tapé chiffre après chiffre ne se demande qu\'une fois, entier');

	}

	public function testVatIsAskedOnceItIsTyped(): void {

		$this->assertEquals([['0', '50'], ['5.5', '50'], ['5.5', '45']], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			await answer(0, answers.first);
			["5", "5.5"].forEach(value => type(get(`[name="vatRate"]`), value));
			await wait(1000);
			await answer(1, answers.first);
			["4", "45"].forEach(value => type(get(`[name="vatReversal"]`), value));
			await wait(1000);
			return requests.map(({body}) => [body.get("vatRate"), body.get("vatReversal")]);
		'), 'le taux puis le reversement tapés se demandent une fois chacun, entiers');

	}

	public function testKeyReleasedInAFieldKeepsTheCalculation(): void {

		$this->assertEquals([1, TRUE], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			["vatRate", "vatReversal"].forEach(name => emit(get(`[name="${name}"]`), "keyup"));
			await answer(0, answers.first);
			await wait(1000);
			return [requests.length, get("#asset-dispose-table").textContent.includes("800,00")];
		'), 'la touche Tab relâchée dans des champs inchangés n\'écarte pas le calcul en route');

	}

	public function testAnswerKeepsThePriceBeingTyped(): void {

		$this->assertEquals(['950'], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			type(get(`[name="amountSold"]`), "950");
			await answer(0, answers.nominal);
			return [get(`[name="amountSold"]`).value];
		'), 'le prix proposé pour le motif, arrivé pendant la frappe, ne remplace pas celui que l\'on tape');

	}

	public function testDateChangedDuringTheSendIsCalculated(): void {

		$this->assertEquals(['2026-07-31', '2026-08-31'], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			await answer(0, answers.first);
			run(get("#panel-asset-dispose"), "new Ajax.Query(this).url(this.dataset.ajaxForm).body({}).fetch()");
			type(get(`[name="endedDate"]`), "2026-07-31");
			await answer(1, []);
			type(get(`[name="endedDate"]`), "2026-08-31");
			return requests.slice(2).map(({body}) => body.get("endedDate"));
		'), 'une date changée pendant un enregistrement refusé se calcule, et les suivantes aussi');

	}

	public function testSubmitIsClosedDuringTheCalculation(): void {

		$this->assertEquals([TRUE, FALSE], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			const closed = [get("#submit-dispose-asset").disabled];
			await answer(0, answers.first);
			return closed.concat([get("#submit-dispose-asset").disabled]);
		'), 'le bouton est fermé pendant le calcul, puis rendu');

	}

	public function testSubmitWaitsForTheRateOfTheNewDate(): void {

		$this->assertEquals([TRUE, FALSE, ''], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			await answer(0, answers.first);
			type(get(`[name="endedDate"]`), "2027-01-15");
			type(get(`[name="amountSold"]`), "950");
			await answer(1, answers.rateAsked);
			const closed = get("#submit-dispose-asset").disabled;
			await wait(1000);
			await answer(2, answers.rateAsked);
			return [closed, get("#submit-dispose-asset").disabled, get(`[name="vatRate"]`).value];
		'), 'un prix tapé pendant le calcul de la date ne rouvre pas le bouton sur le 0 proposé en 2026, que la réponse suivante vide');

	}

	public function testAnswerIsDroppedOnceTheReasonIsCleared(): void {

		$this->assertEquals([1, ''], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			choose(get(`[name="disposalReason"]`), "");
			await answer(0, answers.first);
			return [requests.length, get("#asset-dispose-table").textContent];
		'), 'les écritures d\'un motif vidé depuis ne s\'affichent pas');

	}

	public function testPriceIsNotAskedOnceTheReasonIsCleared(): void {

		$this->assertEquals(['sale'], $this->play('
			choose(get(`[name="disposalReason"]`), "sale");
			await answer(0, answers.first);
			type(get(`[name="amountSold"]`), "950");
			choose(get(`[name="disposalReason"]`), "");
			await wait(1000);
			return requests.map(({body}) => body.get("disposalReason"));
		'), 'le prix tapé juste avant de vider le motif ne se demande pas pour ce motif');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/asset/:doDispose', ['id' => 'panel-asset-dispose', 'data-url-calculate' => '/asset/:calculateDispose']);
			$h .= $form->hidden('id', PHP_INT_MAX);
			$h .= $form->date('endedDate', '2026-06-30', attributes: ['onchange' => 'Asset.recalculate();']);
			$h .= $form->select('disposalReason', [Asset::SALE => 'Vente', Asset::SCRAPPING => 'Mise au rebut'], attributes: [
				'placeholder' => 'Choisir',
				'onchange' => 'Asset.onchangeStatus(this);',
				'data-amount-reasons' => Asset::SALE,
				'data-amount-required-reasons' => Asset::SALE,
				'data-third-party-reasons' => Asset::SALE,
				'data-in-kind-reasons' => '',
			]);
			$h .= '<div data-wrapper="amountSold" class="hide" oninput="Asset.amountChange();">';
				$h .= '<span data-amount-sold-required class="hide"></span>'.$form->number('amountSold').'<div id="asset-dispose-withdrawal-info" class="hide"></div>';
			$h .= '</div>';
			$h .= new RegisterUi()->getDisposeVatRateGroup(TRUE, 0.0).new RegisterUi()->getDisposeVatReversalGroup(50.0);
			$h .= '<div data-wrapper="thirdPartyGroup" class="hide"></div><div data-wrapper="result" class="hide"></div>';
			$h .= '<div data-wrapper="operations" class="hide"><div id="asset-dispose-table"></div></div>';
			$h .= $form->submit('Enregistrer', ['id' => 'submit-dispose-asset']);
		$h .= $form->close();

		$getAnswer = fn(float $netValue): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#asset-dispose-table')->innerHtml(new RegisterUi()->getPanelOperationsTable(new \Collection([
			new \journal\Operation(['accountLabel' => '67500000', 'description' => 'Valeur nette', 'type' => \journal\Operation::DEBIT, 'amount' => $netValue]),
		]))));

		return $this->playScreen(
			['accounting/asset/static/js/asset.js'],
			['dispose' => $h],
			[
				'first' => $getAnswer(800.0),
				'last' => $getAnswer(600.0),
				'nominal' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#panel-asset-dispose [name="amountSold"]')->value(100.0)),
				'rateAsked' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#panel-asset-dispose [data-wrapper="vatRate"]')->outerHtml(new RegisterUi()->getDisposeVatRateGroup(TRUE, NULL))),
			],
			'open(screens.dispose);'.$scenario
		);

	}

}
?>
