<?php
return new class extends \data\UpgradeLib {

	/*
	 * Les ateliers du référentiel (`referenceProduction`) prennent partout l'id qu'ils portent en production. Le lot
	 * R-productions-liens fait citer ces ateliers par id, l'API publique rend l'id seul, et le bac à sable reçoit chaque
	 * nuit les lignes de référentiel de la production sous leurs ids (`sandbox\ReferenceLib`) : un id qui désigne un autre
	 * atelier d'un environnement à l'autre ferait pointer une copie, un appel d'API ou un test sur le mauvais atelier.
	 *
	 * La liste `IDS` est lue en production le 2026-12-19 : la production fait foi, et n'y voit
	 * rien à faire. Une base dont un atelier porte un autre id le reprend, et dans la même transaction les deux colonnes
	 * qui citent déjà ces ids changent avec lui, `referenceAnimalSpecies.production` dans la base commune et
	 * `animalSpecies.production` dans chaque base de structure. Un atelier absent de la base n'y est pas créé, un atelier
	 * absent de `IDS` garde son id.
	 *
	 * Après ce script, tout atelier ajouté au référentiel s'insère avec un id explicite, le même dans tous les
	 * environnements, pris après le plus grand id de la production.
	 */

	// fqn => id en production, dans l'ordre des ids.
	private const IDS = [
		'maraichage' => 1,
		'legume' => 2,
		'arboriculture' => 3,
		'grande-culture' => 4,
		'vigne' => 5,
		'petit-fruit' => 6,
		'fleur' => 7,
		'semence' => 8,
		'horticulture' => 9,
		'ppam' => 10,
		'champignon' => 11,
		'bovin' => 12,
		'caprin' => 13,
		'equin' => 14,
		'ovin' => 15,
		'porcin' => 16,
		'volaille' => 17,
		'apiculture' => 18,
		'cuniculture' => 19,
		'boulangerie' => 20,
		'brasserie' => 21,
		'conserverie' => 22,
		'cosmetique' => 23,
		'restauration' => 24,
		'transformation' => 25,
		'other' => 26,
		'heliciculture' => 27,
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasTable($base, 'referenceProduction') and
				$this->getMoves($base) !== []
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasTable($base, 'referenceProduction') === FALSE) {
				continue;
			}

			$moves = $this->getMoves($base);

			if($moves === []) {
				continue;
			}

			$this->assertFree($base);
			$this->move($base, $moves);

			// Les ids intermédiaires ont fait monter le compteur de la table : il revient juste après le plus grand id. Un
			// passage arrêté entre la transaction et cette ligne laisse le compteur haut, sans effet : tout atelier ajouté
			// au référentiel s'insère avec un id explicite.
			\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`referenceProduction` AUTO_INCREMENT = 1, ALGORITHM=INPLACE, LOCK=NONE');

		}

		// Tout script qui écrit dans `referenceProduction` efface la liste mise en cache par `reference\ProductionLib::getAll()`.
		\Cache::redis()->delete('reference-production-all');

	}

	/**
	 * Les ateliers de la base dont l'id diffère de celui de la production, id actuel => id de la production. Un atelier
	 * absent de `IDS` ne compte pas : un fqn renommé plus tard sous le même id n'en fait pas un script à rejouer.
	 *
	 * @return array<int, int>
	 */
	private function getMoves(string $base): array {

		$moves = [];

		foreach($this->getRows($base) as $id => $fqn) {

			if(
				array_key_exists($fqn, self::IDS) and
				$id !== self::IDS[$fqn]
			) {
				$moves[$id] = self::IDS[$fqn];
			}

		}

		return $moves;

	}

	/**
	 * Lève sur un atelier absent de `IDS` qui tient l'id d'un autre : il faudrait le déplacer aussi, et rien ne dit où.
	 * Seul `run()` le demande, avant toute écriture.
	 */
	private function assertFree(string $base): void {

		foreach($this->getRows($base) as $id => $fqn) {

			if(
				array_key_exists($fqn, self::IDS) === FALSE and
				in_array($id, self::IDS, TRUE)
			) {
				throw new \Exception('L\'atelier '.$fqn.' de '.$base.' tient l\'id '.$id.', celui d\'un autre atelier en production');
			}

		}

	}

	/**
	 * @return array<int, string> id => fqn
	 */
	private function getRows(string $base): array {

		$rows = \structure\Structure::model()->pdo()
			->select('SELECT id, fqn FROM `'.$base.'`.`referenceProduction`')
			->fetchAll(\PDO::FETCH_KEY_PAIR);

		return array_combine(array_map(intval(...), array_keys($rows)), $rows);

	}

	/**
	 * Les ids changent dans une seule transaction, les colonnes qui les citent avec eux : un passage interrompu ne laisse
	 * aucune espèce sur un atelier qui n'est plus le sien. Les lignes déplacées passent par un id intermédiaire, au-dessus
	 * de tout id de la table et de `IDS`, pour qu'aucune ne prenne un id qu'une autre tient encore.
	 *
	 * @param array<int, int> $moves
	 */
	private function move(string $base, array $moves): void {

		$pdo = \structure\Structure::model()->pdo();

		$offset = max(
			(int)$pdo->select('SELECT MAX(id) FROM `'.$base.'`.`referenceProduction`')->fetchColumn(),
			max(self::IDS)
		);

		$toTemporary = [];
		$toProduction = [];

		foreach($moves as $from => $to) {
			$toTemporary[] = 'WHEN '.$from.' THEN '.($to + $offset);
			$toProduction[] = 'WHEN '.$from.' THEN '.$to;
		}

		$from = implode(', ', array_keys($moves));
		$temporary = implode(', ', array_map(fn(int $to) => $to + $offset, $moves));

		\structure\Structure::model()->beginTransaction();

		try {

			\data\SchemaLib::exec('UPDATE `'.$base.'`.`referenceProduction` SET id = CASE id '.implode(' ', $toTemporary).' END WHERE id IN ('.$from.')');
			\data\SchemaLib::exec('UPDATE `'.$base.'`.`referenceProduction` SET id = id - '.$offset.' WHERE id IN ('.$temporary.')');

			$cites = [];

			if(\data\SchemaLib::hasTable($base, 'referenceAnimalSpecies')) {
				$cites[] = '`'.$base.'`.`referenceAnimalSpecies`';
			}

			$ids = $pdo
				->select('SELECT id FROM `'.$base.'`.`structure`')
				->fetchAll(\PDO::FETCH_COLUMN);

			foreach($ids as $id) {

				$database = \structure\StructureSetting::getDatabaseName(new \structure\Structure(['id' => (int)$id]));

				if(
					\data\SchemaLib::hasDatabase($database) and
					\data\SchemaLib::hasTable($database, 'animalSpecies')
				) {
					$cites[] = '`'.$database.'`.`animalSpecies`';
				}

			}

			foreach($cites as $table) {
				\data\SchemaLib::exec('UPDATE '.$table.' SET production = CASE production '.implode(' ', $toProduction).' END WHERE production IN ('.$from.')');
			}

		} catch(\Throwable $e) {

			\structure\Structure::model()->rollBack();

			throw $e;

		}

		\structure\Structure::model()->commit();

	}

};
?>
