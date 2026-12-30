<?php
return new class extends \data\UpgradeLib {

	/*
	 * Une filière de la mercuriale (`quotationSector`) nomme l'atelier qu'une inscription par la mercuriale crée par
	 * l'id de `reference\Production`, et non plus par son fqn : la colonne `production` passe de texte à entier.
	 *
	 * Le texte prend d'abord l'id, par jointure sur le fqn du référentiel, puis la colonne change de type, les valeurs
	 * étant déjà des nombres. Entre les deux, le tunnel de la mercuriale lit les deux formes, son code étant déployé
	 * avant ce script. Une valeur qui n'est ni vide, ni un fqn, ni l'id en texte d'un métier du référentiel arrête le
	 * script avant toute écriture : le changement de type la refuserait à mi-chemin.
	 */

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasTable($base, 'quotationSector') === FALSE) {
				continue;
			}

			if(
				$this->isText($base) or
				$this->countUnknownIds($base) > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasTable($base, 'quotationSector') === FALSE or
				$this->isText($base) === FALSE
			) {
				continue;
			}

			$unknown = $this->countUnknownFqns($base);

			if($unknown > 0) {
				throw new \Exception($base.' : '.$unknown.' filières citent un métier absent du référentiel, rien n\'est écrit');
			}

			\data\SchemaLib::exec(
				'UPDATE `'.$base.'`.`quotationSector` m1'
				.' JOIN `'.$base.'`.`referenceProduction` m2 ON m2.fqn = m1.production'
				.' SET m1.production = m2.id'
			);

			\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`quotationSector` MODIFY production int unsigned DEFAULT NULL');

		}

		// La liste des métiers ne change pas ici : l'effacer remet seulement le cache d'une heure en accord avec la base
		// au moment où les filières se mettent à citer ses ids.
		\Cache::redis()->delete('reference-production-all');

		// Pendant le déploiement du code qui lit les ateliers sous `structure-production-<id>`, un processus de l'ancien
		// code écrit un atelier en n'effaçant que l'ancienne clé : la nouvelle, remplie juste avant, le tairait 24 h.
		foreach($this->getStructuresWithProductions() as $structureId) {
			\Cache::redis()->delete('structure-production-'.$structureId);
		}

	}

	/**
	 * @return int[]
	 */
	private function getStructuresWithProductions(): array {

		$base = \structure\Production::model()->getDatabase();

		return array_map(intval(...), \structure\Production::model()->pdo()
			->select('SELECT DISTINCT structure FROM `'.$base.'`.`structureProduction`')
			->fetchAll(\PDO::FETCH_COLUMN));

	}

	private function isText(string $base): bool {
		return str_starts_with(\data\SchemaLib::getColumnType($base, 'quotationSector', 'production'), 'varchar');
	}

	/**
	 * Les filières dont le texte n'est pas un fqn du référentiel, sur la colonne encore texte. Un id déjà écrit par un
	 * jeu interrompu entre l'`UPDATE` et le changement de type n'en est pas un, et se trouve par son id.
	 */
	private function countUnknownFqns(string $base): int {

		return (int)\structure\Structure::model()->pdo()
			->select(
				'SELECT COUNT(*) FROM `'.$base.'`.`quotationSector` m1'
				.' LEFT JOIN `'.$base.'`.`referenceProduction` m2 ON m2.fqn = m1.production'
				.' LEFT JOIN `'.$base.'`.`referenceProduction` m3 ON CAST(m3.id AS CHAR) = m1.production'
				.' WHERE m1.production IS NOT NULL AND m2.id IS NULL AND m3.id IS NULL'
			)
			->fetchColumn();

	}

	/**
	 * Les filières dont l'id ne désigne aucun métier du référentiel, sur la colonne entière.
	 */
	private function countUnknownIds(string $base): int {

		return (int)\structure\Structure::model()->pdo()
			->select(
				'SELECT COUNT(*) FROM `'.$base.'`.`quotationSector` m1'
				.' LEFT JOIN `'.$base.'`.`referenceProduction` m2 ON m2.id = m1.production'
				.' WHERE m1.production IS NOT NULL AND m2.id IS NULL'
			)
			->fetchColumn();

	}

};
?>
