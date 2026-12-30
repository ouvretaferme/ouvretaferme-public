<?php
namespace journal;

/**
 * L'intertitre de chaque classe dans le PDF de la balance.
 *
 * Une classe que le plan nomme (1 à 7) s'imprime avec son nom ; une classe sans nom (8, 9) ne dit que son
 * numéro, une seule fois. Le tableau est rendu sans base, sur des lignes posées par le test.
 *
 * Lancement : dev/test package=journal file=BalancePdfClass
 */
class BalancePdfClassTest extends \Test {

	public function testClassWithoutNameOnlySaysItsNumber(): void {

		$titles = $this->getTitles(['801', '890', '901']);

		$this->assertEquals(['Classe 8', 'Classe 9'], $titles, 'une classe sans nom ne répète pas son numéro');

	}

	public function testNamedClassKeepsItsName(): void {

		$titles = $this->getTitles(['101', '215', '310', '411', '512', '606', '701', '890']);

		$this->assertEquals([
			'Classe 1 · Comptes de capitaux',
			'Classe 2 · Comptes d\'immobilisation',
			'Classe 3 · Comptes de stocks et encours',
			'Classe 4 · Comptes de tiers',
			'Classe 5 · Comptes financiers',
			'Classe 6 · Comptes de charges',
			'Classe 7 · Comptes de produits',
			'Classe 8',
		], $titles, 'chaque classe nommée garde son nom, à côté d\'une classe sans nom');

	}

	/**
	 * Le premier libellé de chaque ligne du tableau qui ouvre une classe, dans l'ordre du document.
	 *
	 * @param string[] $accounts
	 * @return string[]
	 */
	private function getTitles(array $accounts): array {

		$balance = [];

		foreach($accounts as $account) {
			$balance[$account] = ['account' => $account, 'accountDetail' => '', 'accountLabel' => 'Compte du test', 'debit' => 100.0, 'credit' => 0.0];
		}

		preg_match_all('/<td>(Classe [^<]*)<\/td>/u', new BalanceUi()->getPdfTBody($balance), $matches);

		return array_map(fn(string $title): string => html_entity_decode($title, ENT_QUOTES), $matches[1]);

	}

}
