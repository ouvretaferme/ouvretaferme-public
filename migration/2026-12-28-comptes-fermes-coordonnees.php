<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'Le téléphone, les adresses, la photo, l\'avatar et le nom d\'entreprise des comptes déjà fermés';

	/*
	 * Efface des comptes déjà fermés ce que `\user\DropLib::closeNow()` efface désormais à la fermeture. Leur nom, leur
	 * prénom et leur SIRET restent. Un compte dont la suppression est demandée garde tout pendant le délai.
	 *
	 * Les fichiers des photos et des modèles d'avatar ne sont plus cités après ce script : le nettoyage de nuit des médias
	 * les retire du disque.
	 */
	private const array PROPERTIES = [
		'phone', 'legalName', 'vignette',
		'invoiceCountry', 'invoiceStreet1', 'invoiceStreet2', 'invoicePostcode', 'invoiceCity',
		'deliveryCountry', 'deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity'
	];

	public function check(): bool {

		return array_all($this->getBases(), fn(string $base) =>
			$this->getUsers($base) === [] and
			$this->getUsersByTable($base, 'userUserAvatar', 'user') === [] and
			$this->getUsersByTable($base, 'userUserAvatarUpload', 'hash') === []
		);

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			$users = $this->getUsersByTable($base, 'userUserAvatar', 'user');

			if($users !== []) {
				\data\SchemaLib::exec('DELETE FROM `'.$base.'`.`userUserAvatar` WHERE user IN ('.implode(', ', $users).')');
			}

			$users = $this->getUsersByTable($base, 'userUserAvatarUpload', 'hash');

			if($users !== []) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`userUserAvatarUpload` SET hash = NULL, bakedIndex = NULL WHERE user IN ('.implode(', ', $users).')');
			}

			$users = $this->getUsers($base);

			if($users !== []) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`user` SET '.implode(', ', array_map(fn(string $property) => $property.' = NULL', $this->getProperties($base))).' WHERE id IN ('.implode(', ', $users).') AND status = \'closed\'');
			}

		}

	}

	private function getProperties(string $base): array {
		return array_values(array_filter(self::PROPERTIES, fn(string $property) => \data\SchemaLib::hasColumn($base, 'user', $property)));
	}

	/**
	 * Les comptes fermés qui portent encore une de ces valeurs.
	 *
	 * @return int[]
	 */
	private function getUsers(string $base): array {

		$properties = $this->getProperties($base);

		if($properties === [] or \data\SchemaLib::hasColumn($base, 'user', 'status') === FALSE) {
			return [];
		}

		return $this->getIds('SELECT id FROM `'.$base.'`.`user` WHERE status = \'closed\' AND ('.implode(' OR ', array_map(fn(string $property) => $property.' IS NOT NULL', $properties)).')');

	}

	/**
	 * Les comptes fermés dont une ligne de `$table` porte encore `$column`.
	 *
	 * @return int[]
	 */
	private function getUsersByTable(string $base, string $table, string $column): array {

		if(
			\data\SchemaLib::hasColumn($base, $table, $column) === FALSE or
			\data\SchemaLib::hasColumn($base, 'user', 'status') === FALSE
		) {
			return [];
		}

		return $this->getIds('SELECT DISTINCT t.user FROM `'.$base.'`.`'.$table.'` t JOIN `'.$base.'`.`user` u ON u.id = t.user WHERE u.status = \'closed\' AND t.'.$column.' IS NOT NULL');

	}

	private function getIds(string $sql): array {
		return array_map(fn(string|int $user): int => (int)$user, \user\User::model()->pdo()->select($sql)->fetchAll(\PDO::FETCH_COLUMN));
	}

};
?>
