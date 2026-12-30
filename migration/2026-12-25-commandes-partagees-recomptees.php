<?php
return new class extends \data\UpgradeLib {

	/*
	 * Sur une boutique partagée, la commande du client porte le nombre et le total des ventes de ses producteurs. Une vente
	 * confirmée depuis le brouillon ou après l'expiration de son panier n'y revenait pas, ni une vente que la page de la
	 * livraison y rattachait, ni, jusqu'au 20 décembre 2026, une vente annulée puis confirmée : la commande gardait un total
	 * faux, ou restait annulée avec une vente à livrer. Le code les reprend désormais ; les commandes déjà fausses se
	 * réalignent ici.
	 */

	/** Les états d'une vente que sa commande compte (`\shop\SaleLib::getValidStatuses()` le 2026-12-25). */
	private const string VALID = "'basket', 'confirmed', 'prepared', 'delivered'";

	public function check(): bool {
		return array_all($this->getBases(), fn(string $base) => $this->getIds($base) === []);
	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Par identifiants, sans verrouiller les ventes que le réalignement ne change pas
			$ids = implode(', ', $this->getIds($base));

			if($ids !== '') {
				\data\SchemaLib::exec('UPDATE '.$base.'.sellingSale p
					JOIN ('.$this->getTotals($base, 'sharedParent IN ('.$ids.')').') t ON t.sharedParent = p.id
					SET p.sharedSales = t.sales, p.priceIncludingVat = t.including, p.priceExcludingVat = t.excluding,
						p.preparationStatus = IF(p.preparationStatus IN ('.self::VALID.'), p.preparationStatus, \'confirmed\')
					WHERE p.id IN ('.$ids.')');
			}

		}

	}

	/**
	 * Les commandes dont le nombre ou le total n'est pas celui de leurs ventes, et celles qui sont fermées avec une vente
	 * confirmée, préparée ou livrée. Une commande qui n'a plus de vente n'en est pas : elle garde ce que le client avait commandé.
	 *
	 * @return int[]
	 */
	private function getIds(string $base): array {

		if(\data\SchemaLib::hasColumn($base, 'sellingSale', 'sharedParent') === FALSE) {
			return [];
		}

		return array_map(fn(string $id): int => (int)$id, \selling\Sale::model()->pdo()
			->select('SELECT p.id
				FROM ('.$this->getTotals($base, 'sharedParent IS NOT NULL').') t
				JOIN '.$base.'.sellingSale p ON p.id = t.sharedParent
				WHERE IF(p.preparationStatus IN ('.self::VALID.'), NOT (p.sharedSales <=> t.sales AND p.priceIncludingVat <=> t.including), t.active > 0)')
			->fetchAll(\PDO::FETCH_COLUMN));

	}

	private function getTotals(string $base, string $where): string {

		return 'SELECT sharedParent, COUNT(*) AS sales, SUM(preparationStatus != \'basket\') AS active,
				ROUND(SUM(COALESCE(priceIncludingVat, 0)), 2) AS including, ROUND(SUM(COALESCE(priceExcludingVat, 0)), 2) AS excluding
			FROM '.$base.'.sellingSale
			WHERE '.$where.' AND preparationStatus IN ('.self::VALID.')
			GROUP BY sharedParent';

	}

};
?>
