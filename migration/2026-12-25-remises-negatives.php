<?php
return new class extends \data\UpgradeLib {

	/*
	 * Une remise en euros posée sur un avoir devenait négative : son plafond, la somme des articles rendus, l'est lui-même.
	 * Le code l'arrête à zéro depuis le 19 novembre 2026. La remise n'a porté sur aucun montant de ces ventes, seul
	 * l'affichage la lit encore : elle revient à zéro, et le total de la vente ne change pas.
	 */

	public function check(): bool {
		return array_all($this->getBases(), fn(string $base) => $this->getIds($base) === []);
	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// `discountValue` n'a pas d'index : l'écriture passe par les identifiants, sans verrouiller la table
			$ids = $this->getIds($base);

			if($ids !== []) {
				\data\SchemaLib::exec('UPDATE '.$base.'.sellingSale SET discountValue = 0 WHERE id IN ('.implode(', ', $ids).') AND discountValue < 0');
			}

		}

	}

	/**
	 * @return int[]
	 */
	private function getIds(string $base): array {

		if(\data\SchemaLib::hasColumn($base, 'sellingSale', 'discountValue') === FALSE) {
			return [];
		}

		return array_map(fn(string $id): int => (int)$id, \selling\Sale::model()->pdo()
			->select('SELECT id FROM '.$base.'.sellingSale WHERE discountValue < 0')
			->fetchAll(\PDO::FETCH_COLUMN));

	}

};
?>
