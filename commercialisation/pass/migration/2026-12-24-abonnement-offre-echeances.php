<?php
return new class extends \data\UpgradeLib {

	/*
	 * Le nombre d'échéances que l'offre propose à un nouvel abonné. Les offres existantes reçoivent la valeur par défaut,
	 * une fois, celle que le panneau d'ajout propose déjà ; les abonnements portent le leur (`pass.payments`) et ne
	 * changent pas.
	 */
	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'payments') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'payments') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`passOffer` ADD COLUMN `payments` tinyint unsigned NOT NULL DEFAULT 1 AFTER `paymentMode`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
