<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'Le SIRET des comptes déjà fermés';

	/*
	 * Efface des comptes déjà fermés le SIRET, que `\user\DropLib::closeNow()` efface désormais à la fermeture.
	 */
	private const string WHERE = 'status = \'closed\' AND siret IS NOT NULL';

	public function check(): bool {
		return array_all($this->getBases(), fn(string $base) => $this->exists($base) === FALSE);
	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if($this->exists($base)) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`user` SET siret = NULL WHERE '.self::WHERE);
			}

		}

	}

	private function exists(string $base): bool {

		return (
			\data\SchemaLib::hasColumn($base, 'user', 'siret') and
			\user\User::model()->pdo()->select('SELECT id FROM `'.$base.'`.`user` WHERE '.self::WHERE.' LIMIT 1')->fetchAll(\PDO::FETCH_COLUMN) !== []
		);

	}

};
?>
