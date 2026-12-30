<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * S'inscrire à plusieurs contrats redemande le montant d'un contrat à chaque geste fait dans sa section. Chaque section
 * montre le montant de son dernier geste, quel que soit l'ordre des réponses, sans attendre ni effacer celui d'une autre.
 *
 * Sans base, et sur un formulaire réduit à ce que lisent les gestes, celui du produit partant des contrats, des
 * distributions et des règlements d'une AMAP. Les montants et les réponses passent par l'interface.
 *
 * Lancement : dev/test package=amap file=SubscriptionSelectionLatest
 */
class SubscriptionSelectionLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testAmountIsTheOneOfTheLastNumber(): void {

		$this->assertEquals(['300,00 €', '200,00 €'], $this->play('
			type(getNumber(1), "2");
			type(getNumber(1), "3");
			await answer(1, answers.first3);
			await answer(0, answers.first2);
			return getAmounts();
		'), 'le montant de deux paniers, arrivé après, ne remplace pas celui de trois');

	}

	public function testEachSectionKeepsItsAmount(): void {

		$this->assertEquals(['200,00 €', '400,00 €'], $this->play('
			type(getNumber(1), "2");
			type(getNumber(2), "2");
			await answer(1, answers.second2);
			await answer(0, answers.first2);
			return getAmounts();
		'), 'le geste fait dans la seconde section n\'écarte pas la réponse attendue par la première');

	}

	public function testRequestCarriesTheOtherAmount(): void {

		$this->assertEquals([['1', '100', '200'], ['2', '300', '200']], $this->play('
			type(getNumber(1), "3");
			await answer(0, answers.first3);
			type(getNumber(2), "2");
			return requests.map(({body}) => [body.get("section"), body.get("amounts[1]"), body.get("amounts[2]")]);
		'), 'le total de l\'envoi se refait avec le montant que la première section vient de recevoir');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/subscription:doSubscribeSelection', ['id' => 'subscription-selection-form', 'data-planned' => '/amap/subscription:plannedSelection']);

			foreach([1 => 100.0, 2 => 200.0] as $contract => $amount) {
				$h .= SubscriptionUi::getSelectionAmount($contract, $amount);
				$h .= '<div data-selection-contract="'.$contract.'">'.$form->number('number['.$contract.']', 1).'</div>';
			}

			$h .= SubscriptionUi::getSubscribeSelectionShare(2, ['contract' => 300.0, 'membership' => NULL, 'total' => 300.0]);

		$h .= $form->close();

		$getAnswer = fn(int $contract, float $amount, float $amountOther): array => $this->getScreenAnswer('amap/subscription', 'plannedSelection', [
			'eContract' => new Contract(['id' => $contract, 'profile' => Contract::SEASON_BASKET]),
			'eSubscription' => new Subscription(['amountShown' => $amount, 'paymentsPlanned' => [], 'paymentsPlannedByCount' => []]),
			'amountsOther' => [$amountOther],
			'share' => ['contract' => $amount + $amountOther, 'membership' => NULL, 'total' => $amount + $amountOther],
			'fw' => NULL
		]);

		return $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['selection' => $h],
			['first2' => $getAnswer(1, 200.0, 200.0), 'first3' => $getAnswer(1, 300.0, 200.0), 'second2' => $getAnswer(2, 400.0, 100.0)],
			'
				const getNumber = contract => get(`[name="number[${contract}]"]`);
				// Les espaces d\'un montant sont insécables
				const getAmounts = () => [1, 2].map(contract => get(`#subscription-selection-${contract}-amount`).textContent.replace(/\s/g, " "));

				open(screens.selection);
			'.$scenario
		);

	}

}
?>
