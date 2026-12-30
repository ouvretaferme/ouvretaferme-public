<?php
namespace pass;

/**
 * Le package ouvert à toutes les structures, une passe ne lit que celles qui ont un abonnement ou une échéance qui la
 * concerne (`PaymentLib::getStructures()`), et la liste des tests la borne (`PassSetting::$structures`). Aucune passe n'est
 * jouée ici sans cette liste : elle parcourrait les abonnements des autres structures de la base.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=PassStructures
 */
class PassStructuresTest extends PassFixtureTest {

	public function testWithoutSubscription(): void {

		$read = fn(): array => $this->readDecor(fn() => Pass::model());

		$this->assertEquals([], $read(), 'témoin : aucune structure du décor n\'a d\'abonnement');

		$this->subscribe($this->createOffer(), ['payments' => 3]);

		$this->assertEquals([\structure\FixtureLib::F1], $read(), 'celle qui en a un, sans les autres');

	}

	// Chaque état se lit seul ; que chaque passe demande les siens se juge en la jouant (`CardResumed`, `WalletResume`, `CardDebit`)
	public function testStatus(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		foreach([
			Pass::ACTIVE => [TRUE, TRUE, TRUE],
			Pass::CLOSED => [FALSE, TRUE, TRUE],
			Pass::CANCELED => [FALSE, FALSE, TRUE],
		] as $status => $expected) {

			// Écrit sans build() : seul compte l'état que lisent les passes
			Pass::model()->update($ePass, ['status' => $status]);

			$this->assertEquals($expected, array_map(fn(\Closure $select) => $this->readDecor($select) === [\structure\FixtureLib::F1], [
				fn() => Pass::model()->whereStatus(Pass::ACTIVE),
				fn() => Pass::model()->whereStatus('IN', [Pass::ACTIVE, Pass::CLOSED]),
				fn() => Pass::model(),
			]), $status.' : en cours, en cours ou terminé, tous');

		}

	}

	public function testDueAt(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = PaymentLib::getByPass($ePass)->first()['dueAt'];

		$read = fn(string $date): array => $this->readDecor(fn() => Payment::model()->whereDueAt('IN', [$date]));

		$this->assertEquals([\structure\FixtureLib::F1], $read($dueAt), 'le jour de l\'échéance');
		$this->assertEquals([], $read(date('Y-m-d', strtotime($dueAt.' + 1 day'))), 'un jour sans échéance');

	}

	public function testBounded(): void {

		$this->subscribe($this->createOffer(), ['payments' => 3]);

		$read = fn(): array => PaymentLib::getStructures(Pass::model())->getIds();

		$this->assertEquals([\structure\FixtureLib::F1], $this->runOpen($read), 'la liste borne la passe au décor');
		$this->assertEquals([], $read(), 'une liste vide ne lit aucune structure');

	}

	// Les structures du décor que la passe lit quand aucune liste ne la borne : lecture seule, les autres structures de la base
	// en sont écartées ensuite
	private function readDecor(\Closure $select): array {

		$structures = PassSetting::$structures;
		PassSetting::$structures = NULL;

		try {
			$ids = PaymentLib::getStructures($select())->getIds();
		} finally {
			PassSetting::$structures = $structures;
		}

		return array_values(array_intersect([\structure\FixtureLib::F1, \structure\FixtureLib::F2, \structure\FixtureLib::F3], $ids));

	}

}
?>
