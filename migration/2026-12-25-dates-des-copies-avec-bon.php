<?php
return new class extends \data\UpgradeLib {

	/*
	 * La copie d'une vente et son avoir gardaient la date du bon de livraison de la vente d'origine, que la facture
	 * affiche avant celle de la livraison. `2026-12-25-copies-de-ventes.php` a vidé cette date sur les copies sans bon à
	 * elles. Ce script la vide aussi sur les autres, tant que leur facture peut encore changer : une facture clôturée
	 * garde les dates imprimées.
	 */

	/** Le code ne reprend plus la date depuis le 2026-12-25 : sur une copie plus récente, la structure l'a choisie. */
	private const string COPIED_BEFORE = '2026-12-26 00:00:00';

	public function check(): bool {
		return array_all($this->getBases(), fn(string $base) => $this->getDated($base) === []);
	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Les colonnes lues n'ont pas toutes d'index : l'écriture passe par les identifiants, sans verrouiller la table
			$dated = $this->getDated($base);

			if($dated !== []) {
				\data\SchemaLib::exec('UPDATE '.$base.'.sellingSale SET deliveryNoteDate = NULL WHERE id IN ('.implode(', ', $dated).')');
			}

		}

	}

	/**
	 * Les copies et les avoirs datés du bon d'une vente dont ils descendent, et dont la facture n'est pas clôturée. Une
	 * copie de copie se compare à toute sa lignée : le premier script a pu vider la date de la vente intermédiaire.
	 *
	 * @return int[]
	 */
	private function getDated(string $base): array {

		if(
			\data\SchemaLib::hasColumn($base, 'sellingSale', 'deliveryNoteDate') === FALSE or
			\data\SchemaLib::hasColumn($base, 'sellingInvoice', 'closed') === FALSE
		) {
			return [];
		}

		return array_map(fn(string $id): int => (int)$id, \selling\Sale::model()->pdo()
			->select('WITH RECURSIVE lineage (id, noteDate, origin) AS (
					SELECT c.id, c.deliveryNoteDate, c.duplicateOf
					FROM '.$base.'.sellingSale c
					WHERE c.duplicateOf > 0 AND c.deliveryNoteDate <> c.deliveredAt AND c.createdAt < \''.self::COPIED_BEFORE.'\'
					UNION DISTINCT
					SELECT l.id, l.noteDate, o.duplicateOf
					FROM lineage l
					JOIN '.$base.'.sellingSale o ON o.id = l.origin
					WHERE o.duplicateOf > 0
				)
				SELECT DISTINCT c.id
				FROM lineage l
				JOIN '.$base.'.sellingSale o ON o.id = l.origin AND o.deliveryNoteDate = l.noteDate
				JOIN '.$base.'.sellingSale c ON c.id = l.id
				LEFT JOIN '.$base.'.sellingInvoice i ON i.id = c.invoice
				WHERE c.invoice IS NULL OR i.closed = 0
				ORDER BY c.id')
			->fetchAll(\PDO::FETCH_COLUMN));

	}

};
?>
