<?php
return new class extends \data\UpgradeLib {

	/**
	 * La mention d'exonération d'une livraison de biens dans l'Union européenne : la colonne `mentionArticle262Ter` de
	 * `sellingInvoice`, éteinte sur toute facture existante, qui garde la mention de son émission. Aucune reprise.
	 */
	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'sellingInvoice', 'mentionArticle262Ter') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'sellingInvoice', 'mentionArticle262Ter') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.sellingInvoice ADD COLUMN mentionArticle262Ter tinyint(1) NOT NULL DEFAULT 0 AFTER mentionArticle262, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
