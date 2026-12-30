<?php
return new class extends \data\UpgradeLib {

	/*
	 * Des comptes du plan générique livrés sans compte de TVA, ou reliés à l'envers, désignent le leur : la saisie d'une
	 * redevance au 651 proposait « Avec TVA (déductible) » à 0 %. Une cession ou une concession de droits est une
	 * prestation de services (article 256 du CGI, IV, 1°) : le 651 est au 44566 et le 751 au 44571. Un escompte accordé
	 * réduit la base de la vente (article 267 du CGI, II, 1°) : le 665 est au 44571 et le 765, son pendant chez
	 * l'acheteur, au 44566. Le plan association portait ces deux-là inversés. Le 21 du plan général portait un texte vide.
	 *
	 * Seul le dernier plan de chaque type est touché, celui que lit un exercice neuf (`PlanLib::getLastByType()`), et
	 * seulement un compte qui porte encore la valeur livrée. Les plans des structures les reçoivent par `MigrateLib`, à la connexion.
	 *
	 * Le script vit dans son package, que `data/upgrade` ne lit que là où il est installé
	 * (`UpgradeLib::getDirectories()`) ; la garde de `getRemaining()` le redit.
	 */

	public function check(): bool {

		return $this->getRemaining() === [];

	}

	public function run(): void {

		foreach($this->getRemaining() as [$eGenericAccount, $vatClass]) {

			$fw = new \FailWatch();

			$eGenericAccount->build(['vatClass'], ['vatClass' => $vatClass]);

			$fw->validate();

			\company\GenericAccountLib::update($eGenericAccount, ['vatClass']);

			echo 'Plan générique '.$eGenericAccount['type'].' : '.$eGenericAccount['class'].' '.($vatClass === NULL ? 'sans compte de TVA' : 'relié au '.$vatClass)."\n";

		}

	}

	/** @return list<array{0: \company\GenericAccount, 1: ?string}> chaque compte à reprendre et le compte de TVA à lui donner */
	private function getRemaining(): array {

		if(\structure\StructureSetting::hasAccountingApp() === FALSE) {
			return [];
		}

		$remaining = [];

		foreach([
			['agricultural', ['619', '651'], NULL, '44566'],
			['agricultural', ['751'], NULL, '44571'],
			['general', ['4091', '6475', '651', '6511', '6516', '6518', '765'], NULL, '44566'],
			['general', ['4191', '665', '751', '7511', '7516', '7518'], NULL, '44571'],
			['general', ['21'], '', NULL],
			['association', ['4091', '6475'], NULL, '44566'],
			['association', ['4191'], NULL, '44571'],
			['association', ['665'], '44566', '44571'],
			['association', ['765'], '44571', '44566'],
		] as [$type, $classes, $from, $to]) {

			$ePlan = \company\Plan::model()
				->select(['id'])
				->whereType($type)
				->sort(['year' => SORT_DESC])
				->get();

			if($ePlan->empty()) {
				continue;
			}

			$cGenericAccount = \company\GenericAccount::model()
				->select(['id', 'class', 'type', 'vatClass'])
				->wherePlan($ePlan)
				->whereClass('IN', $classes)
				->whereVatClass($from)
				->sort(['class' => SORT_ASC])
				->getCollection();

			foreach($cGenericAccount as $eGenericAccount) {
				$remaining[] = [$eGenericAccount, $to];
			}

		}

		return $remaining;

	}

};
?>
