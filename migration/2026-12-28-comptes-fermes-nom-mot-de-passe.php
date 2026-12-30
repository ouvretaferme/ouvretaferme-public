<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'Le nom, le prénom et le mot de passe chiffré des comptes déjà fermés';

	/*
	 * Efface des comptes déjà fermés ce que `\user\DropLib::closeNow()` efface désormais à la fermeture. Une personne sans
	 * compte (`visibility` à `private`), inscrite par une structure dans son équipe, garde son nom.
	 */
	private const string NAME = 'Compte supprimé';

	private const string USER = 'status = \'closed\' AND visibility = \'public\' AND (firstName IS NOT NULL OR lastName != \''.self::NAME.'\')';

	// Une ligne détachée de son compte est celle d'un compte fermé : la fermeture est seule à la détacher
	private const string AUTH = 'user IS NULL AND userArchive IS NOT NULL AND (password IS NOT NULL OR passwordHash IS NOT NULL OR hashExpirationDate IS NOT NULL)';

	public function check(): bool {

		return array_all($this->getBases(), fn(string $base) =>
			$this->exists($base, 'user', 'visibility', self::USER) === FALSE and
			$this->exists($base, 'userUserAuth', 'userArchive', self::AUTH) === FALSE
		);

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if($this->exists($base, 'user', 'visibility', self::USER)) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`user` SET firstName = NULL, lastName = \''.self::NAME.'\' WHERE '.self::USER);
			}

			if($this->exists($base, 'userUserAuth', 'userArchive', self::AUTH)) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`userUserAuth` SET password = NULL, passwordHash = NULL, hashExpirationDate = NULL WHERE '.self::AUTH);
			}

		}

	}

	private function exists(string $base, string $table, string $column, string $where): bool {

		return (
			\data\SchemaLib::hasColumn($base, $table, $column) and
			\user\User::model()->pdo()->select('SELECT id FROM `'.$base.'`.`'.$table.'` WHERE '.$where.' LIMIT 1')->fetchAll(\PDO::FETCH_COLUMN) !== []
		);

	}

};
?>
