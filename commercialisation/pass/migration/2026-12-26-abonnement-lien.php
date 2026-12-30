<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'passOffer', 'key') === FALSE or
				$this->hasUniqueKey($base) === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'key') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`passOffer` ADD COLUMN `key` CHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `shops`, ALGORITHM=INSTANT');
			}

			// La colonne est vide partout : l'index unique se pose sans bloquer les écritures
			if($this->hasUniqueKey($base) === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`passOffer` ADD UNIQUE INDEX `passOffer_unique_0` (`key`), ALGORITHM=INPLACE, LOCK=NONE');
			}

		}

	}

	// Un index se reconnait à ses colonnes, son nom changeant d'une base à l'autre (`SchemaLib::getIndexes()`)
	private function hasUniqueKey(string $base): bool {
		return in_array(['key'], \data\SchemaLib::getIndexes($base, 'passOffer'), TRUE);
	}

};
?>
