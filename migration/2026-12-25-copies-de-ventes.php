<?php
return new class extends \data\UpgradeLib {

	/*
	 * La copie d'une vente et son avoir gardaient deux choses de la vente d'origine : la date de son bon de livraison et,
	 * sur une boutique partagée, la place dans la commande du client. Le code ne les reprend plus.
	 *
	 * - Une date reprise dont aucun bon n'a été créé s'efface : le bon proposera la date de la livraison.
	 * - Une copie livrée un autre jour sort de la commande, dont le nombre de ventes et le total se recomptent. Livrée le
	 *   même jour, elle y remplace la vente annulée ou rendue par un avoir, et y reste, comme l'avoir.
	 */

	/** Les états d'une vente que sa commande compte, en base (`\shop\SaleLib::getValidStatuses()` le 2026-12-25). */
	private const string VALID = "'basket', 'confirmed', 'prepared', 'delivered'";

	public function check(): bool {
		return array_all($this->getBases(), fn(string $base) => $this->getDated($base) === [] and $this->getOrdered($base) === []);
	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Les colonnes lues n'ont pas toutes d'index : les écritures passent par les identifiants, sans verrouiller la table
			$dated = $this->getDated($base);

			if($dated !== []) {
				\data\SchemaLib::exec('UPDATE '.$base.'.sellingSale SET deliveryNoteDate = NULL WHERE id IN ('.implode(', ', $dated).')');
			}

			$ordered = $this->getOrdered($base);

			if($ordered === []) {
				continue;
			}

			$sales = implode(', ', array_keys($ordered));
			$orders = implode(', ', array_unique($ordered));

			// Une copie détachée ne se retrouve plus : sans la transaction, un arrêt entre les deux laisserait la commande à son ancien total
			\selling\Sale::model()->beginTransaction();

				\data\SchemaLib::exec('UPDATE '.$base.'.sellingSale SET sharedParent = NULL, sharedCustomer = IF(shopDate IS NULL, NULL, sharedCustomer) WHERE id IN ('.$sales.')');

				\data\SchemaLib::exec('UPDATE '.$base.'.sellingSale p
					JOIN (
						SELECT sharedParent, COUNT(*) AS sales, ROUND(SUM(priceIncludingVat), 2) AS including, ROUND(SUM(priceExcludingVat), 2) AS excluding
						FROM '.$base.'.sellingSale
						WHERE sharedParent IN ('.$orders.') AND preparationStatus IN ('.self::VALID.')
						GROUP BY sharedParent
					) t ON t.sharedParent = p.id
					SET p.sharedSales = t.sales, p.priceIncludingVat = t.including, p.priceExcludingVat = t.excluding
					WHERE p.id IN ('.$orders.') AND p.preparationStatus IN ('.self::VALID.')');

			\selling\Sale::model()->commit();

		}

	}

	/**
	 * Les copies et les avoirs datés du bon de leur vente d'origine, sans bon à eux.
	 *
	 * @return int[]
	 */
	private function getDated(string $base): array {

		if(\data\SchemaLib::hasColumn($base, 'sellingSale', 'deliveryNoteDate') === FALSE) {
			return [];
		}

		return array_map(fn(string $id): int => (int)$id, \selling\Sale::model()->pdo()
			->select('SELECT c.id
				FROM '.$base.'.sellingSale c
				JOIN '.$base.'.sellingSale o ON o.id = c.duplicateOf
				WHERE c.duplicateOf > 0 AND c.deliveryNoteDate = o.deliveryNoteDate AND c.deliveryNoteDate <> c.deliveredAt
					AND NOT EXISTS (SELECT 1 FROM '.$base.'.sellingPdf d WHERE d.sale = c.id AND d.type = \'delivery-note\')')
			->fetchAll(\PDO::FETCH_COLUMN));

	}

	/**
	 * La commande de chaque copie livrée un autre jour que sa vente d'origine, par identifiant de copie. Une commande qui
	 * n'a plus que des copies reste en l'état : les en sortir la laisserait vide.
	 *
	 * @return array<int, int>
	 */
	private function getOrdered(string $base): array {

		if(\data\SchemaLib::hasColumn($base, 'sellingSale', 'sharedParent') === FALSE) {
			return [];
		}

		$rows = \selling\Sale::model()->pdo()
			->select('SELECT c.id, c.sharedParent
				FROM '.$base.'.sellingSale c
				JOIN '.$base.'.sellingSale o ON o.id = c.duplicateOf
				WHERE c.duplicateOf > 0 AND c.sharedParent = o.sharedParent AND c.deliveredAt <> o.deliveredAt AND c.priceExcludingVat >= 0
					AND EXISTS (
						SELECT 1 FROM '.$base.'.sellingSale f
						WHERE f.sharedParent = c.sharedParent AND f.duplicateOf IS NULL AND f.preparationStatus IN ('.self::VALID.')
					)')
			->fetchAll(\PDO::FETCH_KEY_PAIR);

		return array_map(fn(string $order): int => (int)$order, $rows);

	}

};
?>
