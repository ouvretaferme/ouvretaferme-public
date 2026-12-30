<?php
return new class extends \data\UpgradeLib {

	const MODULES = ['trial\\Trial' => 'trial', 'trial\\Variety' => 'trialVariety', 'trial\\Criterion' => 'trialCriterion', 'trial\\CriterionChoice' => 'trialCriterionChoice'];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureFeature', 'hasCommunityTrial') === FALSE) {
				return FALSE;
			}

			foreach(self::MODULES as $table) {
				if(\data\SchemaLib::hasTable($base, $table) === FALSE) {
					return FALSE;
				}
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureFeature', 'hasCommunityTrial') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`structureFeature` ADD COLUMN hasCommunityTrial TINYINT(1) NOT NULL DEFAULT 0 AFTER hasCommunityAid, ALGORITHM=INSTANT');
			}

			foreach(self::MODULES as $module => $table) {

				if(\data\SchemaLib::hasTable($base, $table)) {
					continue;
				}

				// `init()` crée la table dans la base de son modèle, toujours la base commune : la
				// redirection la fait créer dans chacune des bases de `getBases()`.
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

};
?>
