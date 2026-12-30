<?php
return new class extends \data\UpgradeLib {

	// Tout ce que les analyses lisent d'une vente : le total se calcule sans revenir à la table
	private const array COLUMNS = ['structure', 'preparationStatus', 'deliveredAt', 'profile', 'pass', 'priceExcludingVat', 'marketSales'];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if($this->hasIndex($base) === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Posé sans bloquer les écritures
			if($this->hasIndex($base) === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`sellingSale` ADD INDEX `sellingSale_index_12` (`structure`, `preparationStatus`, `deliveredAt`, `profile`, `pass`, `priceExcludingVat`, `marketSales`), ALGORITHM=INPLACE, LOCK=NONE');
			}

		}

	}

	// Un index se reconnait à ses colonnes, son nom changeant d'une base à l'autre (`SchemaLib::getIndexes()`).
	private function hasIndex(string $base): bool {
		return in_array(self::COLUMNS, \data\SchemaLib::getIndexes($base, 'sellingSale'), TRUE);
	}

};
?>
