<?php
return new class extends \data\UpgradeLib {

	/*
	 * Un règlement que la comptabilité, un cahier de caisse ou la banque cite ne se modifie ni ne se supprime plus : l'import
	 * comptable le clôt, le cahier le verrouille, le rapprochement le rend non modifiable. Les trois colonnes sont arrivées
	 * après des règlements déjà cités, et la migration des rapprochements d'avril a rattaché les derniers après la requête
	 * qui les figeait : ceux-là s'ouvrent encore. Le script leur donne l'état que le code pose depuis.
	 *
	 * La date borne la reprise à ce passé. La dernière colonne, `locked`, date du 26 mai 2026.
	 */
	const BEFORE = '2026-05-27';

	const COLUMNS = ['accountingHash', 'cash', 'cashflow', 'updatable', 'locked', 'closed', 'closedAt', 'createdAt'];

	/** Ce qui s'écrit, puis les règlements ouverts qui l'attendent. L'ordre compte : un règlement clos sort des deux autres. */
	const STATES = [
		'updatable = 0' => 'cashflow IS NOT NULL AND updatable = 1 AND closed = 0',
		'locked = 1' => 'cash IS NOT NULL AND locked = 0 AND closed = 0',
		'closed = 1, closedAt = NOW()' => 'accountingHash IS NOT NULL AND closed = 0',
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if($this->hasColumns($base) === FALSE) {
				continue;
			}

			foreach(self::STATES as $where) {
				if($this->getIds($base, $where) !== []) {
					return FALSE;
				}
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if($this->hasColumns($base) === FALSE) {
				continue;
			}

			foreach(self::STATES as $set => $where) {

				// `cash` et `cashflow` n'ont pas d'index : l'écriture passe par les identifiants, sans verrouiller la table
				$ids = $this->getIds($base, $where);

				if($ids !== []) {
					\data\SchemaLib::exec('UPDATE '.$base.'.payment SET '.$set.' WHERE id IN ('.implode(', ', $ids).') AND '.$where);
				}

			}

		}

	}

	/**
	 * @return int[]
	 */
	private function getIds(string $base, string $where): array {

		return array_map(fn(string $id): int => (int)$id, \payment\Payment::model()->pdo()
			->select('SELECT id FROM '.$base.'.payment WHERE '.$where.' AND createdAt < "'.self::BEFORE.'"')
			->fetchAll(\PDO::FETCH_COLUMN));

	}

	private function hasColumns(string $base): bool {
		return array_all(self::COLUMNS, fn(string $column) => \data\SchemaLib::hasColumn($base, 'payment', $column));
	}

};
?>
