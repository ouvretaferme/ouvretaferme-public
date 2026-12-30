<?php
return new class extends \data\UpgradeLib {

	/*
	 * Le compte 6615 « Intérêts des comptes courants et des dépôts créditeurs » entre au dernier plan générique agricole,
	 * celui que lit le premier exercice d'une structure (`PlanLib::getLastByType()`). Le règlement ANC n° 2020-04 (art. 131-1) renvoie au plan
	 * comptable général, qui le porte, sous réserve d'aménagements dont aucun ne vise le 661. Le plan des exercices déjà
	 * créés le reçoit par `MigrateLib::do401`.
	 *
	 * Le script vit dans son package, que `data/upgrade` ne lit que là où il est installé
	 * (`UpgradeLib::getDirectories()`) ; la garde de `check()` le redit.
	 */

	const CLASS_NUMBER = '6615';
	const DESCRIPTION = 'Intérêts des comptes courants et des dépôts créditeurs';

	public function check(): bool {

		if(\structure\StructureSetting::hasAccountingApp() === FALSE) {
			return TRUE;
		}

		$ePlan = $this->getLastPlan();

		return ($ePlan->empty() or $this->exists($ePlan));

	}

	public function run(): void {

		if($this->check()) {
			return;
		}

		$fw = new \FailWatch();

		$eGenericAccount = new \company\GenericAccount();
		$eGenericAccount->build(['class', 'description', 'type'], [
			'class' => self::CLASS_NUMBER,
			'description' => self::DESCRIPTION,
			'type' => \company\Plan::AGRICULTURAL,
		]);
		$eGenericAccount['plan'] = $this->getLastPlan();

		$fw->validate();

		\company\GenericAccountLib::create($eGenericAccount);

		echo 'Plan générique agricole : '.self::CLASS_NUMBER.' créé'."\n";

	}

	/**
	 * Le plan que rend `PlanLib::getLastByType()`, lu par les seules colonnes que `check()` nomme : `data/upgrade`
	 * rappelle `check()` avec le code du jour, et la sélection complète du module lèverait sur une base en retard
	 * d'une colonne posée plus tard. Une base sans ces colonnes n'a pas de plan à compléter.
	 */
	private function getLastPlan(): \company\Plan {

		$base = \company\Plan::model()->getDatabase();

		foreach(['id', 'type', 'year'] as $column) {
			if(\data\SchemaLib::hasColumn($base, 'companyPlan', $column) === FALSE) {
				return new \company\Plan();
			}
		}

		return \company\Plan::model()
			->select(['id'])
			->whereType(\company\Plan::AGRICULTURAL)
			->sort(['year' => SORT_DESC])
			->get();

	}

	private function exists(\company\Plan $ePlan): bool {

		return \company\GenericAccount::model()
			->wherePlan($ePlan)
			->whereClass(self::CLASS_NUMBER)
			->exists();

	}

};
?>
