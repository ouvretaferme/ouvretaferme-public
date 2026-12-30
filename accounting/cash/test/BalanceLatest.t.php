<?php
namespace cash;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Les deux panneaux de la caisse qui recalculent un solde à la frappe : « Constater un écart de caisse » à chaque date et
 * « Corriger le solde initial » à chaque montant. Le solde montré est celui de la dernière saisie quel que soit l'ordre
 * des réponses, une seule demande part quand la saisie s'arrête, et la réponse demandée par le panneau d'un cahier ne
 * s'écrit pas dans celui d'un autre.
 *
 * Sans base : les cahiers sont construits à la main. Les panneaux et les réponses sont ceux de l'interface.
 *
 * Lancement : dev/test package=cash file=BalanceLatest
 */
class BalanceLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function setUp(): void {

		parent::setUp();

		// Un identifiant qu'aucune structure ne porte, que les adresses des panneaux recopient
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX]));

	}

	public function tearDown(): void {

		\structure\Structure::resetConnected();

		parent::tearDown();

	}

	public function testBalanceIsTheOneOfTheLastDate(): void {

		$this->assertEquals(["150,00\u{00A0}€"], $this->playBalance('
			type(get(`[name="date"]`), "2026-12-01");
			await wait(300);
			type(get(`[name="date"]`), "2026-12-15");
			await wait(300);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [get("#current-balance").textContent];
		'), 'le solde de la première date, arrivé après, ne remplace pas celui de la seconde');

	}

	public function testBalanceIsAskedOnceTheDateIsTyped(): void {

		$this->assertEquals(['2026-12-15'], $this->playBalance('
			type(get(`[name="date"]`), "2026-12-01");
			await wait(200);
			type(get(`[name="date"]`), "2026-12-15");
			await wait(300);
			return requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("date"));
		'), 'deux dates choisies coup sur coup ne demandent que le solde de la seconde');

	}

	public function testBalanceDoesNotReachThePanelOfAnotherRegister(): void {

		$this->assertEquals(["80,00\u{00A0}€"], $this->playBalance('
			type(get(`[name="date"]`), "2026-12-01");
			await wait(300);
			open(screens.other);
			await answer(0, answers.first);
			return [get("#current-balance").textContent];
		'), 'le solde demandé par le panneau quitté ne s\'écrit pas dans celui d\'un autre cahier');

	}

	public function testInitialCorrectionIsTheOneOfTheLastAmount(): void {

		$this->assertEquals(["+50,00\u{00A0}€", TRUE], $this->playInitial('
			type(get(`[name="expected"]`), "14");
			await wait(300);
			type(get(`[name="expected"]`), "150");
			await wait(300);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [get("#cash-initial-correction").textContent, get("#cash-initial-weigh").textContent.includes("de 300,00\u00a0€ à 350,00\u00a0€")];
		'), 'la correction du premier montant, arrivée après, ne remplace pas celle du second, ni ce qu\'elle change au solde');

	}

	public function testInitialCorrectionIsAskedOnceTheAmountIsTyped(): void {

		$this->assertEquals(['150'], $this->playInitial('
			type(get(`[name="expected"]`), "1");
			await wait(100);
			type(get(`[name="expected"]`), "15");
			await wait(100);
			type(get(`[name="expected"]`), "150");
			await wait(300);
			return requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("expected"));
		'), 'trois chiffres tapés de suite ne demandent que la correction du montant entier');

	}

	public function testInitialCorrectionDoesNotReachThePanelOfAnotherRegister(): void {

		$this->assertEquals(["0,00\u{00A0}€"], $this->playInitial('
			type(get(`[name="expected"]`), "14");
			await wait(300);
			open(screens.other);
			await answer(0, answers.first);
			return [get("#cash-initial-correction").textContent];
		'), 'la correction demandée par le panneau quitté ne s\'écrit pas dans celui d\'un autre cahier');

	}

	/** `$scenario` joué sur le panneau « Constater un écart de caisse », où `screens.other` est celui d'un autre cahier. */
	private function playBalance(string $scenario): ?array {

		$getRegister = fn(int $id, float $balance): Register => new Register(['id' => $id, 'closedAt' => NULL, 'balance' => $balance]);

		return $this->play(
			array_map(fn(Register $eRegister) => new CashUi()->updateBalance($eRegister), ['register' => $getRegister(1, 300.0), 'other' => $getRegister(2, 80.0)]),
			array_map(fn(Register $eRegister) => $this->getScreenAnswer('cash/cash', 'computeBalance', ['e' => $eRegister]), ['first' => $getRegister(1, 40.0), 'last' => $getRegister(1, 150.0)]),
			$scenario
		);

	}

	/** Le même jeu sur le panneau « Corriger le solde initial » d'un cahier commencé avec 100 €, qui en porte 300. */
	private function playInitial(string $scenario): ?array {

		$getRegister = fn(int $id, float $correction): Register => new Register([
			'id' => $id,
			'paymentMethod' => new \payment\Method(['fqn' => \payment\MethodLib::CASH]),
			'balance' => 300.0,
			'eCashInitial' => new Cash(['date' => '2026-01-01']),
			'initialAmount' => 100.0,
			'initialExpected' => 100.0 + $correction,
			'initialCorrection' => $correction,
			'initialBalanceAfter' => 300.0 + $correction,
			'initialCorrections' => 0,
			'initialCorrectionDates' => ['min' => '2026-01-01', 'max' => NULL],
			'initialOthers' => 0,
			'initialKept' => []
		]);

		return $this->play(
			array_map(fn(Register $eRegister) => new CashUi()->updateInitial($eRegister), ['register' => $getRegister(1, 0.0), 'other' => $getRegister(2, 0.0)]),
			array_map(fn(Register $eRegister) => $this->getScreenAnswer('cash/cash', 'computeInitial', ['e' => $eRegister]), ['first' => $getRegister(1, -86.0), 'last' => $getRegister(1, 50.0)]),
			$scenario
		);

	}

	private function play(array $panels, array $answers, string $scenario): ?array {

		return $this->playScreen(
			['accounting/cash/static/js/cash.js'],
			array_map(fn(\Panel $panel) => $panel->body, $panels),
			$answers,
			'open(screens.register);'.$scenario
		);

	}

}
?>
