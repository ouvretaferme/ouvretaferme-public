<?php
return new class extends \data\UpgradeLib {

	/*
	 * Cinq espèces du référentiel acceptent un mot de plus, et le concombre deux. Les mots existent tous, seules les listes changent.
	 *
	 * Les sept s'écrivent dans une seule transaction : un seul accepté prouve que tous l'ont été. `check()` s'en contente, pour
	 * qu'un mot retiré plus tard d'une liste n'y revienne pas (README, « Un semis ne se rejoue pas »). Une espèce ou un mot
	 * absent arrête le script, sans quoi ce manque passerait pour joué.
	 */

	private const ADDED = [
		'tomate' => ['verte'],
		'aubergine' => ['verte'],
		'carotte' => ['ronde'],
		'betterave' => ['longue'],
		'radis-botte' => ['blanc'],
		'concombre' => ['jaune', 'blanc'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'referencePlant', 'tagsAccepted') === FALSE or
				\data\SchemaLib::hasColumn($base, 'referencePlantTag', 'fqn') === FALSE or
				$this->countAccepted($base) === 0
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

				foreach(self::ADDED as $plantFqn => $words) {
					$this->addAccepted($base, $plantFqn, $words);
				}

			} catch(\Throwable $e) {

				\reference\Plant::model()->rollBack();

				throw $e;

			}

			\reference\Plant::model()->commit();

		}

	}

	/** Combien des sept mots leur espèce accepte déjà. */
	private function countAccepted(string $base): int {

		$pdo = \reference\Plant::model()->pdo();
		$pairs = [];

		foreach(self::ADDED as $plantFqn => $words) {
			foreach($words as $word) {
				$pairs[] = '('.$pdo->api->quote($plantFqn).', '.$pdo->api->quote($word).')';
			}
		}

		return (int)$pdo->selectUnique('SELECT COUNT(*) FROM `'.$base.'`.`referencePlant` p JOIN `'.$base.'`.`referencePlantTag` t ON JSON_CONTAINS(p.tagsAccepted, CAST(t.id AS JSON)) WHERE (p.fqn, t.fqn) IN ('.implode(', ', $pairs).')');

	}

	/**
	 * Les mots gagnés se rangent après ceux que l'espèce accepte déjà, dont l'ordre ne change pas.
	 */
	private function addAccepted(string $base, string $plantFqn, array $words): void {

		$pdo = \reference\Plant::model()->pdo();

		$value = $pdo->selectUnique('SELECT tagsAccepted FROM `'.$base.'`.`referencePlant` WHERE fqn = '.$pdo->api->quote($plantFqn));

		if($value === NULL) {
			throw new \Exception('Espèce absente du référentiel : '.$plantFqn);
		}

		$accepted = json_decode($value, TRUE, flags: JSON_THROW_ON_ERROR);
		$changed = $accepted;

		foreach($words as $word) {

			$tag = $pdo->selectUnique('SELECT id FROM `'.$base.'`.`referencePlantTag` WHERE fqn = '.$pdo->api->quote($word));

			if($tag === NULL) {
				throw new \Exception('Mot absent du référentiel : '.$word);
			}

			// La liste porte des nombres : écrit en texte, l'id n'y serait plus reconnu
			$changed[] = (int)$tag;

		}

		$changed = array_values(array_unique($changed));

		if($changed !== $accepted) {
			\data\SchemaLib::exec('UPDATE `'.$base.'`.`referencePlant` SET tagsAccepted = '.$pdo->api->quote(json_encode($changed)).' WHERE fqn = '.$pdo->api->quote($plantFqn));
		}

	}

};
?>
