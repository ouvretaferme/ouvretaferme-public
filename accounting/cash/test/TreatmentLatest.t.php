<?php
namespace cash;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Sur une ligne de caisse sans justificatif, le traitement refait les champs, et le compte le choix du traitement. L'écran est
 * celui du dernier choix, quel que soit l'ordre des réponses, y compris quand le traitement est changé juste après le compte.
 *
 * Sans base : la ligne est construite à la main, et le choix du traitement passe par l'interface. Le champ du compte, que
 * l'interface ne rend qu'avec le plan comptable, est un champ simple.
 *
 * Lancement : dev/test package=cash file=TreatmentLatest
 */
class TreatmentLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testFieldsAreTheOnesOfTheLastTreatment(): void {

		$this->assertEquals([['charge', 'not-charge'], ['not-charge', '455']], $this->play('
			click(getTreatment("charge"));
			click(getTreatment("not-charge"));
			await answer(1, answers.notCharge);
			await answer(0, answers.charge);
			return [requests.map(({url}) => url.searchParams.get("missingTreatment")), getShown()];
		'), 'les champs d\'un premier traitement, arrivés après, ne remplacent pas ceux du second');

	}

	public function testTreatmentChosenAfterTheAccountStays(): void {

		$this->assertEquals([['not-charge', '455']], $this->play('
			chooseAccount("606");
			click(getTreatment("not-charge"));
			await answer(1, answers.notCharge);
			await answer(0, answers.account);
			return [getShown()];
		'), 'le choix rendu pour le compte, arrivé après, ne remet pas le traitement d\'avant');

	}

	public function testChoiceIsTheOneOfTheLastAccount(): void {

		$this->assertEquals([['606', '625'], 'charge'], $this->play('
			chooseAccount("606");
			chooseAccount("625");
			await answer(1, answers.account);
			await answer(0, answers.none);
			return [requests.map(({url}) => url.searchParams.get("accountNumber")), getShown()[0]];
		'), 'le premier compte, qui ne reçoit pas de traitement, ne retire pas le choix du second');

	}

	public function testChoiceLeavesWithTheLastAccount(): void {

		$this->assertEquals([FALSE], $this->play('
			chooseAccount("606");
			chooseAccount("625");
			await answer(0, answers.account);
			await answer(1, answers.none);
			return [document.querySelector(`[name="isWithoutProof"]`) !== null];
		'), 'les réponses arrivées dans l\'ordre, le choix du premier compte ne reste pas sous le second, qui n\'en a pas');

	}

	public function testAccountChosenAfterTheTreatmentKeepsItsFields(): void {

		$this->assertEquals([['not-charge', '455']], $this->play('
			click(getTreatment("not-charge"));
			chooseAccount("606");
			await answer(1, answers.accountNotCharge);
			await answer(0, answers.notCharge);
			return [getShown()];
		'), 'un compte choisi juste après le traitement ne retire pas les champs que ce traitement demande');

	}

	private function play(string $scenario): ?array {

		$getWithoutProof = fn(?string $treatment, bool $accepted = TRUE): string => new CashUi()->getWithoutProofField(new \util\FormUi(), new Cash([
			'id' => PHP_INT_MAX, 'proofStatus' => Cash::MISSING, 'proofReason' => \proof\OperationMissing::LOST, 'missingTreatment' => $treatment,
			'withoutProof' => $accepted ? ['isCivil' => TRUE, 'level' => 'normal', 'kind' => \proof\WithoutProofLib::INDIVIDUAL, 'cumul' => 120.0, 'hasVat' => TRUE] : NULL,
		]));

		$getFields = fn(?string $treatment, string $account): string => '<div id="cash-treatment" data-url="/cash/cash:withoutProofTreatment?id=1">'.
			$getWithoutProof($treatment).'<input type="hidden" name="accountNumber" value="'.$account.'"/></div>';

		$getAnswer = fn(string $selector, string $html): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs($selector)->outerHtml($html));

		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => new \financialYear\FinancialYear()]));

		try {

			$form = new \util\FormUi();
			$screen = $form->openAjax('/cash/cash:doUpdate').$getFields(NULL, '602').$form->close();

			$answers = [
				'charge' => $getAnswer('#cash-treatment', $getFields(\proof\WithoutProofLib::CHARGE, '602')),
				'notCharge' => $getAnswer('#cash-treatment', $getFields(\proof\WithoutProofLib::NOT_CHARGE, '455')),
				'account' => $getAnswer('#cash-without-proof', $getWithoutProof(\proof\WithoutProofLib::CHARGE)),
				'accountNotCharge' => $getAnswer('#cash-without-proof', $getWithoutProof(\proof\WithoutProofLib::NOT_CHARGE)),
				'none' => $getAnswer('#cash-without-proof', $getWithoutProof(NULL, accepted: FALSE)),
			];

		} finally {
			\structure\Structure::resetConnected();
		}

		return $this->playScreen(
			['accounting/cash/static/js/cash.js', 'accounting/proof/static/js/withoutProof.js'],
			['cash' => $screen],
			$answers,
			'
				const getTreatment = value => get(`[name="isWithoutProof"][value="${value}"]`);
				const chooseAccount = account => run(document.body, `ProofWithoutProof.changeCashAccount("${account}")`);
				const getShown = () => [document.querySelector(`[name="isWithoutProof"]:checked`)?.value, get(`[name="accountNumber"]`).value];
				open(screens.cash);
				'.$scenario
		);

	}

}
?>
