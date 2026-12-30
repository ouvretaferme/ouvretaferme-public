<?php
namespace quotation;

/**
 * Une ferme sans atelier coté n'est pas attendue par la collecte, et y compte dès qu'elle donne un prix : elle entre
 * alors au numérateur et au dénominateur à la fois. Un prix retiré ou périmé la fait ressortir des deux, sans qu'elle
 * devienne une ferme à relancer, et la fin de la collecte garde celles qui y comptaient.
 *
 * Le décor et le jeu des routes viennent de `ResponseRouteTest`. F1, sans atelier, répond par la filière propre au
 * réseau, et F2, qui a un atelier de maraichage, est attendue et ne répond pas : elle prouve que chaque lecture compte.
 *
 * Lancement : dev/test package=quotation file=ResponseCount
 */
class ResponseCountTest extends ResponseRouteTest {

	const ADMIN = 'decor.f1.admin@example.org';

	/** La case de la filière propre au réseau. */
	private string $key;

	public function setUp(): void {

		parent::setUp();

		$this->key = $this->createQuotationNetwork($this->getNetwork())['id'].'_'.Suggestion::PRIVATE;

		foreach([\structure\FixtureLib::F1, \structure\FixtureLib::F2] as $structure) {
			$this->removeProductions($structure);
			$this->removePrices($structure);
		}

		$this->addProduction(\structure\FixtureLib::F2);

		// La demande est partie : la collecte se relance
		$this->updateCollect(['requestedAt' => \Clock::datetime()]);

	}

	private function updateCollect(array $values): void {

		CollectLib::update(new Collect(['id' => $this->eCollect['id']] + $values), array_keys($values));
		$this->forgetMemoization();

	}

	private function getCollect(): Collect {
		return CollectLib::getFilledByCommunity($this->getNetwork(), TRUE, new \user\User())[$this->eCollect['id']];
	}

	/** @return array{0: int, 1: int, 2: int, 3: int} Répondues, sans réponse, total et à relancer, comme la liste des collectes les compte. */
	private function getCounts(): array {

		$eCollect = $this->getCollect();

		return [$eCollect['answers']['answered'], $eCollect['answers']['pending'], $eCollect['answers']['total'], $eCollect['remindable']];

	}

	private function assertAwaited(): bool {

		$counts = $this->getCounts();

		return $this->assertDecorPresent($counts[0] === 0 and $counts[1] > 0 and $counts[3] > 0, 'la collecte attend F2 et la relance, aucune réponse, lu : '.json_encode($counts));

	}

	/** F1 donne son prix à la filière du réseau, jusqu'au bout de l'étape. */
	private function answer(): void {

		$this->sendPrices(self::ADMIN, [$this->key => '12']);

		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN, \structure\FixtureLib::F1, [])[0], 'F1 répond');
		$this->assertEquals([$this->key => 12.0], $this->getOpenPrices(), 'son prix est en cours');

	}

	public function testAnAnswerCountsOnBothSides(): void {

		if($this->assertAwaited() === FALSE) {
			return;
		}

		$before = $this->getCounts();
		[$answered, $pending, $total, $remindable] = $before;

		$this->assertFalse($this->isAnswered($this->getUser(self::ADMIN), \structure\FixtureLib::F1), 'F1 n\'est pas concernée');

		$this->answer();

		$this->assertEquals([$answered + 1, $pending, $total + 1, $remindable], $this->getCounts(), 'une réponse de plus sur une ferme de plus');
		$this->assertTrue($this->isAnswered($this->getUser(self::ADMIN), \structure\FixtureLib::F1), 'et son administrateur la lit répondue');

		$this->assertEquals(\ViewAction::class, $this->sendPrices(self::ADMIN, [$this->key => ''])[0], 'F1 retire son prix');
		$this->assertEquals([], $this->getOpenPrices(), 'plus aucun prix n\'est en cours');

		$this->assertEquals($before, $this->getCounts(), 'elle ressort des deux côtés, et n\'est pas à relancer');
		$this->assertFalse($this->isAnswered($this->getUser(self::ADMIN), \structure\FixtureLib::F1), 'son administrateur ne la lit plus concernée');

	}

	public function testAnExpiredPriceLeavesBothSides(): void {

		if($this->assertAwaited() === FALSE) {
			return;
		}

		// Ouverte assez longtemps pour qu'un prix y périme
		$this->updateCollect(['endsAt' => date('Y-m-d', \Clock::shift('+'.(QuotationSetting::VALIDITY_MONTHS + 2).' month'))]);

		$before = $this->getCounts();

		$this->answer();

		$this->assertEquals([$before[0] + 1, $before[2] + 1], [$this->getCounts()[0], $this->getCounts()[2]], 'F1 compte');

		$this->setClock(date('Y-m-d 12:00:00', \Clock::shift('+'.(QuotationSetting::VALIDITY_MONTHS + 1).' month')));
		$this->forgetMemoization();

		$this->assertEquals([], $this->getOpenPrices(), 'le prix a périmé');
		$this->assertEquals($before, $this->getCounts(), 'F1 ressort des deux côtés, et n\'est pas à relancer');

	}

	/** Ce qui comptait à la fin de la collecte y reste, un prix retiré le lendemain compris. */
	public function testAClosedCollectKeepsTheFarm(): void {

		if($this->assertAwaited() === FALSE) {
			return;
		}

		$this->answer();

		$counts = $this->getCounts();

		CollectLib::close($this->getCollect());
		$this->forgetMemoization();

		$arrested = array_keys(CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id'])['arrested']);

		$this->assertTrue(in_array(\structure\FixtureLib::F2, $arrested, TRUE), 'la ferme attendue est de la fin de la collecte');
		$this->assertTrue(in_array(\structure\FixtureLib::F1, $arrested, TRUE), 'F1 aussi');
		$this->assertEquals(array_slice($counts, 0, 3), array_slice($this->getCounts(), 0, 3), 'le décompte ne bouge pas');

		$this->removePrices();
		$this->forgetMemoization();

		$this->assertEquals(array_slice($counts, 0, 3), array_slice($this->getCounts(), 0, 3), 'ni quand F1 retire son prix ensuite');

	}

	public function testAClosedCollectLeavesASilentFarmOut(): void {

		if($this->assertAwaited() === FALSE) {
			return;
		}

		CollectLib::close($this->getCollect());
		$this->forgetMemoization();

		$arrested = array_keys(CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id'])['arrested']);

		$this->assertTrue(in_array(\structure\FixtureLib::F2, $arrested, TRUE), 'la ferme attendue est de la fin de la collecte');
		$this->assertFalse(in_array(\structure\FixtureLib::F1, $arrested, TRUE), 'celle qui n\'était pas attendue et n\'a rien dit n\'y entre pas');

	}

}
?>
