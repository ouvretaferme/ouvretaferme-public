<?php
namespace vat;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La déclaration de TVA pendant qu'on la remplit : le serveur recalcule ses totaux à chaque saisie, et la page montre ceux
 * de la dernière quel que soit l'ordre des réponses. La panne d'un ancien calcul ne les dit pas périmés, celle du dernier
 * les laisse périmés, et la réponse demandée par une déclaration ne s'écrit pas dans une autre.
 *
 * En mode expert, un total ne s'ouvre qu'une fois le calcul en route terminé : ce qu'on y écrit reste.
 *
 * Sans base : la déclaration est construite à la main, sur le formulaire de 2025. Les calculs eux-mêmes sont éprouvés par
 * les tests de chaque formulaire.
 *
 * Lancement : dev/test package=vat file=CerfaLatest
 */
class CerfaLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	/** La base à 20 %, qu'on saisit, sa taxe, que la page propose, et le total de la TVA brute, que le serveur calcule. */
	private const BASE = '0207-base';
	private const TAX = '0207';
	private const TOTAL = '16-number';

	public function testTotalIsTheOneOfTheLastAmount(): void {

		$this->assertEquals(['60'], $this->play('
			type(base, 100);
			await wait(300);
			type(base, 300);
			await wait(300);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [total.value];
		'), 'le total du premier montant, arrivé après, ne remplace pas celui du second');

	}

	public function testTotalIsAskedOnceTheAmountIsTyped(): void {

		$this->assertEquals(['300'], $this->play('
			type(base, 3);
			await wait(100);
			type(base, 30);
			await wait(100);
			type(base, 300);
			await wait(300);
			return requests.map(({body}) => body.get(base.name));
		'), 'trois chiffres tapés de suite ne demandent que le calcul du montant entier');

	}

	public function testTaxProposedFromTheAmountIsAskedWithIt(): void {

		$this->assertEquals([['300', '60']], $this->play('
			type(base, 300);
			await wait(300);
			return requests.map(({body}) => [body.get(base.name), body.get("'.self::TAX.'")]);
		'), 'le calcul demandé porte la base saisie et la taxe à 20 % que la page en propose');

	}

	public function testTotalIsNotOutdatedByTheFailureOfAnEarlierCalculation(): void {

		$this->assertEquals(['60', FALSE], $this->play('
			type(base, 100);
			await wait(300);
			type(base, 300);
			await wait(300);
			await answer(1, answers.last);
			await cut(0);
			return [total.value, form.classList.contains("vat-cerfa-stale")];
		'), 'le calcul du premier montant, coupé après la réponse du second, ne dit pas ce total périmé');

	}

	public function testTotalStaysOutdatedWhenTheLastCalculationFails(): void {

		$this->assertEquals(['0', TRUE], $this->play('
			type(base, 100);
			await wait(300);
			type(base, 300);
			await wait(300);
			await cut(1);
			await answer(0, answers.first);
			return [total.value, form.classList.contains("vat-cerfa-stale")];
		'), 'le calcul du second montant a échoué : celui du premier, arrivé après, ne fait pas croire à un total à jour');

	}

	public function testTotalDoesNotReachAnotherDeclaration(): void {

		$this->assertEquals(['90'], $this->play('
			type(base, 100);
			await wait(300);
			open(screens.other);
			await answer(0, answers.first);
			return [get(`[name="${total.name}"]`).value];
		'), 'le total demandé par la déclaration quittée ne s\'écrit pas dans celle qu\'on a ouverte');

	}

	public function testExpertTotalOpensOnceCalculated(): void {

		$this->assertEquals([TRUE, '60', FALSE, '999'], $this->play('
			type(base, 300);
			await wait(300);
			click(expert);
			const wasClosed = total.readOnly;
			await answer(0, answers.last);
			const calculated = total.value;
			type(total, 999);
			await wait(300);
			return [wasClosed, calculated, total.readOnly, total.value];
		'), 'le total s\'ouvre avec le calcul du dernier montant, et ce qu\'on y écrit ensuite reste');

	}

	public function testExpertTotalOpensAtOnceWithoutCalculation(): void {

		$this->assertEquals([FALSE, 0], $this->play('
			click(expert);
			return [total.readOnly, requests.length];
		'), 'aucun calcul en route : le mode expert ouvre le total sans rien demander');

	}

	public function testExpertTotalOpensWhenTheCalculationFails(): void {

		$this->assertEquals([TRUE, FALSE], $this->play('
			type(base, 300);
			await wait(300);
			click(expert);
			const wasClosed = total.readOnly;
			await cut(0);
			return [wasClosed, total.readOnly];
		'), 'un calcul en échec ne laisse pas le total fermé');

	}

	public function testExpertTotalClosesWhileAccountingAmountsComeBack(): void {

		$this->assertEquals([FALSE, TRUE, '20', FALSE], $this->play('
			click(expert);
			type(base, 300);
			const wasOpen = total.readOnly;
			click(get(`[onclick="VatCerfa.restoreCollected(this)"]`));
			const isCalculated = total.readOnly;
			await answer(0, answers.first);
			return [wasOpen, isCalculated, total.value, total.readOnly];
		'), 'en mode expert, « Rétablir » recalcule le total : il se ferme le temps de la réponse, puis se rouvre à jour');

	}

	/**
	 * `$scenario` joué sur une déclaration dont la comptabilité porte 100 € de ventes à 20 %, et dont les totaux sont encore
	 * à zéro. `screens.other` est celle d'une autre période.
	 */
	private function play(string $scenario): ?array {

		return $this->playScreen(
			['accounting/vat/static/js/vat-cerfa.js'],
			[
				'declaration' => $this->getForm('2025-01', 0),
				'other' => $this->getForm('2025-02', 90)
			],
			array_map(fn(int $total) => $this->getScreenAnswer('vat/vat', '/vat/computeCerfa', [
				'computedFields' => [self::TOTAL],
				'cerfa' => [self::TOTAL => $total]
			]), ['first' => 20, 'last' => 60]),
			'
				open(screens.declaration);
				const form = get(".vat-cerfa-form");
				const base = get(`[name="'.self::BASE.'"]`);
				const total = get(`[name="'.self::TOTAL.'"]`);
				const expert = get(`[name="expertMode"]`);
				'.$scenario
		);

	}

	private function getForm(string $month, int $total): string {

		return new Ca3_2025Ui()->getCerfa(
			new \structure\Structure(['id' => PHP_INT_MAX, 'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR]), 'legalPostcode' => '75001']),
			[self::BASE => 100, self::TOTAL => $total],
			[
				'from' => $month.'-01',
				'to' => $month.'-28',
				'limit' => $month.'-28',
				'financialYear' => new \financialYear\FinancialYear(['id' => PHP_INT_MAX, 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING, 'closeDate' => NULL]),
				'openingDeductibleTax' => 0.0,
				'withdrawals' => ['isIndividual' => FALSE, 'isGaec' => FALSE, 'pieces' => []]
			],
			[self::TOTAL],
			collectedData: [self::BASE => 100]
		);

	}

}
?>
