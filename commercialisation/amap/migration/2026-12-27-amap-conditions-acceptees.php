<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'amapSubscription', 'conditions') === FALSE or
				(int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM '.$base.'.amapSubscription s JOIN '.$base.'.amapContract c ON c.id = s.contract WHERE '.self::getMissing()) > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'amapSubscription', 'conditions') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapSubscription ADD COLUMN conditions TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL AFTER acceptConditions, ALGORITHM=INSTANT');
			}

			// Une souscription signée avant le code reçoit le texte du contrat au passage du script, le seul que la base garde.
			\data\SchemaLib::exec('UPDATE '.$base.'.amapSubscription s JOIN '.$base.'.amapContract c ON c.id = s.contract SET s.conditions = c.conditions WHERE '.self::getMissing());

		}

	}

	/** Une souscription qui a accepté des conditions sans en garder le texte. */
	private static function getMissing(): string {
		return 's.acceptConditions = 1 AND s.signedAt IS NOT NULL AND s.conditions IS NULL AND c.conditions IS NOT NULL';
	}

};
?>
