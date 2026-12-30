<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'sales') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Ouvertes partout : c'est ainsi que les offres se vendent aujourd'hui, et le code en place en crée sans nommer la colonne
			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'sales') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`passOffer` ADD COLUMN `sales` enum(\'open\', \'closed\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'open\' AFTER `product`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
