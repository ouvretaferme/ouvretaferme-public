<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'L\'ancienne adresse e-mail des comptes fermés, gardée comme ancien identifiant de connexion';

	/*
	 * Vide `userUserAuth.loginArchive`, où la fermeture d'un compte gardait son adresse e-mail et que rien ne lisait.
	 * `\user\DropLib::closeNow()` n'y écrit plus.
	 */
	public function check(): bool {
		return array_all($this->getBases(), fn(string $base) => $this->hasArchive($base) === FALSE);
	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if($this->hasArchive($base)) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`userUserAuth` SET loginArchive = NULL WHERE loginArchive IS NOT NULL');
			}

		}

	}

	private function hasArchive(string $base): bool {

		return (
			\data\SchemaLib::hasColumn($base, 'userUserAuth', 'loginArchive') and
			\user\User::model()->pdo()->select('SELECT id FROM `'.$base.'`.`userUserAuth` WHERE loginArchive IS NOT NULL LIMIT 1')->fetchAll(\PDO::FETCH_COLUMN) !== []
		);

	}

};
?>
