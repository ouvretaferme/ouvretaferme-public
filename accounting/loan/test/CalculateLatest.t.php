<?php
namespace loan;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Les panneaux d'un emprunt se recalculent à chaque saisie, sans rien écrire. Ce qu'ils montrent est le calcul de la
 * dernière saisie quel que soit l'ordre des réponses. Une date du recalage qui attend le taux et les échéances qu'elle
 * propose les redemande avec la saisie suivante, sauf ceux que l'on a changés depuis.
 *
 * Sans base : l'emprunt est fait à la main, les panneaux et les réponses passent par l'interface.
 *
 * Lancement : dev/test package=loan file=CalculateLatest
 */
class CalculateLatestTest extends \Test {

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

	public function testSettlementIsTheOneOfTheLastDate(): void {

		$this->assertEquals([TRUE], $this->playSettle('
			type(get(`[name="endedAt"]`), "2027-01-31");
			type(get(`[name="endedAt"]`), "2027-06-30");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [get("#loan-settlement").textContent.includes("600,00")];
		'), 'le capital dû fin janvier, arrivé après, ne remplace pas celui de fin juin');

	}

	public function testSettlementStaysWithItsLoan(): void {

		$this->assertEquals([TRUE], $this->playSettle('
			type(get(`[name="endedAt"]`), "2027-01-31");
			// Le panneau d\'un autre emprunt, ouvert à la place, garde le formulaire et en change le contenu
			get("#loan-settle-form .panel-body").renderInner(screens.other);
			await answer(0, answers.first);
			return [get("#loan-settlement").textContent.includes("300,00")];
		'), 'le capital dû du premier emprunt ne s\'écrit pas dans le panneau du second');

	}

	public function testProposalIsTheOneOfTheLastDate(): void {

		$this->assertEquals(['3.1', '18', TRUE], $this->playRealignment('
			type(get(`[name="date"]`), "2027-01-31");
			type(get(`[name="date"]`), "2027-06-30");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [get(`[name="rate"]`).value, get(`[name="dues"]`).value, get("#loan-realignment-remaining").textContent.includes("600,00")];
		'), 'le taux et les échéances de fin janvier, arrivés après, ne remplacent pas ceux de fin juin');

	}

	public function testDateIsProposedAgainUntilItIsAnswered(): void {

		$this->assertEquals([['1', []], ['1', ['rate']], [NULL, []]], $this->playRealignment('
			type(get(`[name="date"]`), "2027-06-30");
			type(get(`[name="rate"]`), "2.9");
			leave(get(`[name="rate"]`));
			await answer(1, answers.last);
			type(get(`[name="capital"]`), "600");
			leave(get(`[name="capital"]`));
			return requests.map(({body}) => [body.get("propose"), body.getAll("keep[]")]);
		'), 'la saisie qui suit la date redemande sa proposition sans toucher au taux changé, et celle qui suit la réponse ne la redemande plus');

	}

	/** `$scenario` joué sur « Solder l'emprunt », où `screens.other` est le contenu du panneau d'un autre emprunt. */
	private function playSettle(string $scenario): ?array {

		$getPanel = fn(int $id, ?float $settlement): \Panel => new LoanUi()->settle(
			new Loan(['id' => $id, 'name' => 'Tracteur', 'endedAt' => NULL, 'settlementAt' => NULL, 'settlement' => $settlement])
		);

		$getAnswer = fn(float $settlement): array => $this->getScreenAnswer('loan/index', 'calculateSettlement', ['settlement' => $settlement]);

		return $this->play(
			$getPanel(1, NULL),
			['first' => $getAnswer(800.0), 'last' => $getAnswer(600.0)],
			$scenario,
			['other' => $getPanel(2, 300.0)->body]
		);

	}

	/** Le même jeu sur « Recaler l'emprunt », dont chaque date propose un taux et des échéances. */
	private function playRealignment(string $scenario): ?array {

		$eRealignment = new Realignment([
			'id' => NULL, 'loan' => new Loan(['id' => 1, 'name' => 'Tracteur']), 'eReading' => new Reading(),
			'date' => '2026-12-01', 'capital' => NULL, 'rate' => 2.5, 'dues' => 24, 'remaining' => 900.0, 'payment' => [],
		]);

		$getAnswer = fn(float $rate, int $dues, float $remaining): array => $this->getScreenAnswer('loan/realignment', 'calculate', [
			'propose' => TRUE, 'proposed' => ['rate', 'dues'], 'proposal' => ['rate' => $rate, 'dues' => $dues],
			'remaining' => $remaining, 'fwDate' => NULL, 'payment' => [],
		]);

		return $this->play(
			new RealignmentUi()->create($eRealignment, FALSE),
			['first' => $getAnswer(2.5, 23, 800.0), 'last' => $getAnswer(3.1, 18, 600.0)],
			$scenario
		);

	}

	private function play(\Panel $panel, array $answers, string $scenario, array $screens = []): ?array {

		return $this->playScreen(
			['accounting/loan/static/js/loan.js'],
			['loan' => $panel->dialogOpen.'<div class="panel-body">'.$panel->body.'</div>'.$panel->dialogClose] + $screens,
			$answers,
			'open(screens.loan);'.$scenario
		);

	}

}
?>
