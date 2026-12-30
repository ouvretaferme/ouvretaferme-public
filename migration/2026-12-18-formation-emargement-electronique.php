<?php
return new class extends \data\UpgradeLib {

	const TABLES = [
		'learningDateSignature' => 'learning\\DateSignature',
		'learningDateSigningLog' => 'learning\\DateSigningLog',
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'learningDate', 'signingHash') === FALSE or
				\data\SchemaLib::hasColumn($base, 'learningDateEnrollment', 'signingCode') === FALSE or
				$this->hasUniqueSigningToken($base) === FALSE
			) {
				return FALSE;
			}

			foreach(array_keys(self::TABLES) as $table) {
				if(\data\SchemaLib::hasTable($base, $table) === FALSE) {
					return FALSE;
				}
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Des colonnes vides ou au mode papier par défaut, posées à leur place du .yml : aucune ligne ne
			// se réécrit, et chaque date garde la feuille papier qu'elle avait.
			if(\data\SchemaLib::hasColumn($base, 'learningDate', 'signing') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDate` ADD COLUMN `signing` ENUM(\'paper\',\'electronic\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'paper\' AFTER `minutes`, ALGORITHM=INSTANT');
			}

			if(\data\SchemaLib::hasColumn($base, 'learningDate', 'signingClosedAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDate` ADD COLUMN `signingClosedAt` DATETIME NULL DEFAULT NULL AFTER `signing`, ALGORITHM=INSTANT');
			}

			if(\data\SchemaLib::hasColumn($base, 'learningDate', 'signingClosedBy') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDate` ADD COLUMN `signingClosedBy` INT UNSIGNED NULL DEFAULT NULL AFTER `signingClosedAt`, ALGORITHM=INSTANT');
			}

			if(\data\SchemaLib::hasColumn($base, 'learningDate', 'signingHash') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDate` ADD COLUMN `signingHash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `signingClosedBy`, ALGORITHM=INSTANT');
			}

			if(\data\SchemaLib::hasColumn($base, 'learningDateEnrollment', 'signingToken') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDateEnrollment` ADD COLUMN `signingToken` CHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `token`, ALGORITHM=INSTANT');
			}

			if(\data\SchemaLib::hasColumn($base, 'learningDateEnrollment', 'signingCode') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDateEnrollment` ADD COLUMN `signingCode` CHAR(4) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `signingToken`, ALGORITHM=INSTANT');
			}

			// La colonne est vide partout : l'index unique se pose sans bloquer les écritures.
			if($this->hasUniqueSigningToken($base) === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDateEnrollment` ADD UNIQUE INDEX `learningDateEnrollment_unique_3` (`signingToken`), ALGORITHM=INPLACE, LOCK=NONE');
			}

			foreach(self::TABLES as $table => $module) {

				if(\data\SchemaLib::hasTable($base, $table)) {
					continue;
				}

				// `init()` crée la table dans la base de son modèle, toujours la base commune : la redirection
				// la fait créer dans chacune des bases de `getBases()`.
				$redirected = \ModuleModel::getRedirectedModules();
				\ModuleModel::redirectModules([$module => $base] + $redirected);

				try {
					new \ModuleAdministration($module)->init();
				} finally {
					\ModuleModel::redirectModules($redirected);
				}

			}

		}

	}

	// Un index se reconnait à ses colonnes, son nom changeant d'une base à l'autre (`SchemaLib::getIndexes()`).
	private function hasUniqueSigningToken(string $base): bool {
		return in_array(['signingToken'], \data\SchemaLib::getIndexes($base, 'learningDateEnrollment'), TRUE);
	}

};
?>
