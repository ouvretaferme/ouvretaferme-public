<?php
return new class extends \data\UpgradeLib {

	/*
	 * Vingt espèces du référentiel gagnent d'autres noms, sous lesquels des structures les saisissent. Ils servent à les
	 * chercher et se lisent sur leur fiche : ni faute d'orthographe, ni pluriel.
	 *
	 * Tous s'écrivent dans une seule transaction : un seul en base prouve qu'ils y ont tous été écrits. `check()` s'en
	 * contente, pour qu'un nom retiré plus tard n'y revienne pas (README, « Un semis ne se rejoue pas »). Une espèce absente
	 * ou un nom qui ne tient pas dans la colonne arrête le script, sans quoi ce manque passerait pour joué.
	 */

	private const ADDED = [
		'abricot' => ['Abricotier'],
		'calendula' => ['Calendula', 'Calendula officinalis'],
		'chou-blanc' => ['Chou cabus blanc'],
		'chou-pak-choi' => ['Pak choy'],
		'chou-pe-tsai' => ['Chou chinois'],
		'ciboule-de-chine' => ['Oignon ciboule'],
		'figue' => ['Figuier'],
		'framboise' => ['Framboisier'],
		'gombo' => ['Okra'],
		'navet' => ['Rabiole'],
		'noix' => ['Noyer'],
		'pois' => ['Petit pois'],
		'pomme' => ['Pommier'],
		'prune' => ['Prunier'],
		'radis-rave' => ['Radis d\'hiver'],
		'reine-marguerite' => ['Aster de Chine'],
		'rutabaga' => ['Chou rutabaga'],
		'statice' => ['Limonium'],
		'vigne' => ['Raisin'],
		'zinnia' => ['Zinnia elegans'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'referencePlant', 'aliases') === FALSE or
				$this->hasAdded($base) === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			\reference\Plant::model()->beginTransaction();

			try {

				foreach(self::ADDED as $plantFqn => $names) {
					$this->addAliases($base, $plantFqn, $names);
				}

			} catch(\Throwable $e) {

				\reference\Plant::model()->rollBack();

				throw $e;

			}

			\reference\Plant::model()->commit();

		}

	}

	private function hasAdded(string $base): bool {

		foreach(self::ADDED as $plantFqn => $names) {

			if(array_intersect($names, $this->split($this->getAliases($base, $plantFqn)['aliases'] ?? NULL)) !== []) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/** Les noms gagnés se rangent après ceux que l'espèce a déjà, dont l'ordre ne change pas. */
	private function addAliases(string $base, string $plantFqn, array $names): void {

		$plant = $this->getAliases($base, $plantFqn);

		if($plant === NULL) {
			throw new \Exception('Espèce absente du référentiel : '.$plantFqn);
		}

		$before = $this->split($plant['aliases']);
		$known = array_map(mb_strtolower(...), $before);
		$added = array_filter($names, fn(string $name) => in_array(mb_strtolower($name), $known, TRUE) === FALSE);

		if($added === []) {
			return;
		}

		$aliases = implode(', ', [...$before, ...$added]);

		[, $aliasesMax] = \reference\Plant::model()->getPropertyRange('aliases');

		if(mb_strlen($aliases) > $aliasesMax) {
			throw new \Exception('Autres noms trop longs : '.$plantFqn);
		}

		$pdo = \reference\Plant::model()->pdo();

		\data\SchemaLib::exec('UPDATE `'.$base.'`.`referencePlant` SET aliases = '.$pdo->api->quote($aliases).' WHERE fqn = '.$pdo->api->quote($plantFqn));

	}

	/** La ligne de l'espèce, réduite à ses autres noms, NULL quand le référentiel ne l'a pas. */
	private function getAliases(string $base, string $plantFqn): ?array {

		$pdo = \reference\Plant::model()->pdo();

		return $pdo->select('SELECT aliases FROM `'.$base.'`.`referencePlant` WHERE fqn = '.$pdo->api->quote($plantFqn))->fetch(\PDO::FETCH_ASSOC) ?: NULL;

	}

	private function split(?string $aliases): array {
		return array_values(array_filter(array_map(trim(...), explode(',', $aliases ?? '')), fn(string $alias) => $alias !== ''));
	}

};
?>
