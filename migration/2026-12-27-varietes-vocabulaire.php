<?php
return new class extends \data\UpgradeLib {

	/*
	 * Trois mots entrent au vocabulaire des variétés, et trois espèces du référentiel changent les mots qu'elles acceptent :
	 * le melon et la courge en gagnent, la laitue perd les deux qui disent où elle est cultivée.
	 *
	 * `check()` ne lit que l'existence des trois mots (README, « Un semis ne se rejoue pas ») : les listes des espèces
	 * pourront changer ensuite sans qu'un passage suivant défasse ce choix. Mots et listes s'écrivent donc dans une seule
	 * transaction, sans laquelle un arrêt entre les deux passerait pour joué.
	 */

	private const WORDS = [
		'charentais' => 'Charentais',
		'galia' => 'Galia',
		'spaghetti' => 'Spaghetti',
	];

	private const ADDED = [
		'melon' => ['charentais', 'galia', 'jaune', 'vert'],
		'courge' => ['spaghetti'],
	];

	private const REMOVED = [
		'laitue' => ['plein-champ', 'sous-abri'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'referencePlantTag', 'fqn') === FALSE or
				array_diff(array_keys(self::WORDS), array_keys($this->getTags($base))) !== []
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			\reference\PlantTag::model()->beginTransaction();

			try {

				$this->createWords($base);

				$tags = $this->getTags($base);

				foreach(array_keys(self::ADDED + self::REMOVED) as $plantFqn) {
					$this->updateAccepted($base, $plantFqn, $tags);
				}

			} catch(\Throwable $e) {

				\reference\PlantTag::model()->rollBack();

				throw $e;

			}

			\reference\PlantTag::model()->commit();

		}

	}

	private function createWords(string $base): void {

		$pdo = \reference\PlantTag::model()->pdo();

		foreach(array_diff_key(self::WORDS, $this->getTags($base)) as $fqn => $name) {
			\data\SchemaLib::exec('INSERT INTO `'.$base.'`.`referencePlantTag` (`fqn`, `usage`, `name`) VALUES ('.$pdo->api->quote($fqn).', \'vegetable\', '.$pdo->api->quote($name).')');
		}

	}

	/**
	 * Les mots gagnés se rangent après ceux que l'espèce accepte déjà, dont l'ordre ne change pas.
	 */
	private function updateAccepted(string $base, string $plantFqn, array $tags): void {

		$pdo = \reference\PlantTag::model()->pdo();

		$value = $pdo
			->select('SELECT tagsAccepted FROM `'.$base.'`.`referencePlant` WHERE fqn = '.$pdo->api->quote($plantFqn))
			->fetchColumn();

		if($value === FALSE) {
			echo 'espèce absente : '.$plantFqn."\n";
			return;
		}

		$accepted = json_decode($value, TRUE, flags: JSON_THROW_ON_ERROR);

		$added = $this->getIds($tags, self::ADDED[$plantFqn] ?? []);
		$removed = $this->getIds($tags, self::REMOVED[$plantFqn] ?? []);

		$changed = array_values(array_diff(array_unique(array_merge($accepted, $added)), $removed));

		if($changed !== $accepted) {
			\data\SchemaLib::exec('UPDATE `'.$base.'`.`referencePlant` SET tagsAccepted = '.$pdo->api->quote(json_encode($changed)).' WHERE fqn = '.$pdo->api->quote($plantFqn));
		}

	}

	/** Les ids des mots, qui diffèrent d'une installation à l'autre. */
	private function getIds(array $tags, array $fqns): array {

		$absent = array_diff($fqns, array_keys($tags));

		if($absent !== []) {
			echo 'mots absents : '.implode(', ', $absent)."\n";
		}

		return array_values(array_intersect_key($tags, array_flip($fqns)));

	}

	/**
	 * @return array<string, int>
	 */
	private function getTags(string $base): array {

		return array_map(
			intval(...),
			\reference\PlantTag::model()->pdo()
				->select('SELECT fqn, id FROM `'.$base.'`.`referencePlantTag`')
				->fetchAll(\PDO::FETCH_KEY_PAIR)
		);

	}

};
?>
