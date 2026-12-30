<?php
return new class extends \data\UpgradeLib {

	/*
	 * Un réseau choisit s'il reçoit un e-mail quand une place d'une de ses dates est réglée
	 * (`payment\LinkLib::postPaymentSucceed()`) : `learningMailPaid` de `structureCommunity`. La colonne
	 * s'ajoute vraie pour tous les réseaux, qui gardent ainsi l'e-mail qu'ils reçoivent déjà.
	 */

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureCommunity', 'learningMailPaid') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureCommunity', 'learningMailPaid') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.structureCommunity ADD COLUMN learningMailPaid TINYINT(1) NOT NULL DEFAULT 1 AFTER learningMailContact, ALGORITHM=INSTANT');
			}

		}

	}

};
