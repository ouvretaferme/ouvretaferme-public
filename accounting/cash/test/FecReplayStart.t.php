<?php
namespace cash;

/**
 * La date à partir de laquelle `FecReplayLib` reprend les mouvements d'un cahier. Un cahier jamais clos prenait celle
 * du lendemain du jour, et aucune pièce n'était reprise.
 *
 * Lancement : dev/test package=cash file=FecReplayStart
 */
class FecReplayStartTest extends \Test {

	private function getStart(?string $closedAt): string {

		return FecReplayLib::getReplayStart(
			new Register(['id' => 1, 'accountNumber' => '53', 'closedAt' => $closedAt]),
			new Cash(['date' => '2026-02-01'])
		)['fromDate'];

	}

	public function testStart(): void {

		$this->assertEquals('2026-02-01', $this->getStart(NULL), 'un cahier jamais clos se reprend à son solde initial');
		$this->assertEquals('2026-04-01', $this->getStart('2026-03-31'), 'un cahier clos, au lendemain de sa clôture');
		$this->assertEquals('2026-02-01', $this->getStart('2026-01-15'), 'jamais avant son solde initial');

	}

}
?>
