<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'Le réglage privé ou public de chaque groupe, colonne visibility de structureCommunity sur la base commune, que plus rien ne lit depuis le temps A du lot G216 (c13ef0b4aa)';

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureCommunity', 'visibility')) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		// Un modèle qui déclare encore la colonne la lit à chaque lecture d'un groupe.
		if(\structure\Community::model()->hasProperty('visibility')) {
			throw new \Exception('structure\Community still declares visibility, nothing is dropped');
		}

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureCommunity', 'visibility')) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`structureCommunity` DROP COLUMN `visibility`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
