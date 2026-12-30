<?php
return new class extends \data\UpgradeLib {

	/*
	 * Le script se reconnaît à ce qu'aucune structure ne porte un autre dessin que celui que ses productions et son
	 * type décident : une reprise interrompue reste donc à jouer. La démonstration n'est pas reprise ici, elle se
	 * reconstruit depuis la base commune, colonne comprise.
	 *
	 * Le dessin se calcule en SQL, par la règle de `StructureLib::getDefaultLogo()` : le modèle nomme les colonnes du
	 * code du jour, que la base n'a pas toutes, ou n'a plus.
	 */
	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'structure', 'defaultLogo') === FALSE or
				$this->getLate($base) !== []
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			$defaultLogo = $this->getDefaultLogo($base);

			// Une ligne à la fois, sans transaction autour : la table des structures reste libre pendant la reprise.
			foreach($this->getLate($base) as $id) {
				\data\SchemaLib::exec('UPDATE `'.$base.'`.`structure` s SET s.defaultLogo = '.$defaultLogo.' WHERE s.id = '.$id);
			}

		}

	}

	/**
	 * Les structures dont le dessin n'est pas celui qu'elles doivent porter.
	 *
	 * @return int[]
	 */
	private function getLate(string $base): array {

		return \structure\Structure::model()->pdo()
			->select('SELECT s.id FROM `'.$base.'`.`structure` s WHERE s.defaultLogo != '.$this->getDefaultLogo($base).' ORDER BY s.id')
			->fetchAll(\PDO::FETCH_COLUMN);

	}

	/**
	 * Le dessin que la structure `s` doit porter : le type d'un groupe, sinon la première production active, sinon `none`.
	 */
	private function getDefaultLogo(string $base): string {

		return 'CASE s.type'
			.' WHEN \'producer\' THEN COALESCE('.$this->getDefaultLogoProduction($base).', \'none\')'
			.' WHEN \'community\' THEN COALESCE(s.communityType, \'none\')'
			.' ELSE s.type END';

	}

	/**
	 * Le dessin de la première production active de `s`, NULL quand elle n'en a pas ou qu'aucun métier ne lui correspond.
	 *
	 * Une production nomme son métier par `fqn`, puis par `production`, l'id de `referenceProduction` posé à côté le
	 * 2026-12-19 : `fqn` se vide ensuite, puis disparaît. Une base neuve joue ce script avant la naissance du référentiel,
	 * le 2026-12-17. Sans lui, un `fqn` ne se compare à aucune liste, et sa forme se vérifie, parce que le dessin entre tel
	 * quel dans l'adresse d'une image : `\z` et non `$`, qui laisse passer un saut de ligne final.
	 */
	private function getDefaultLogoProduction(string $base): string {

		$hasFqn = \data\SchemaLib::hasColumn($base, 'structureProduction', 'fqn');

		if(\data\SchemaLib::hasTable($base, 'referenceProduction') === FALSE) {
			return $hasFqn ?
				'(SELECT IF(p.fqn REGEXP \'\\\\A[a-z0-9-]+\\\\z\', p.fqn, NULL) FROM `'.$base.'`.`structureProduction` p WHERE p.structure = s.id AND p.status = \'active\' ORDER BY p.id LIMIT 1)' :
				'NULL';
		}

		$conditions = [];

		if($hasFqn) {
			$conditions[] = 'r.fqn = p.fqn';
		}

		if(\data\SchemaLib::hasColumn($base, 'structureProduction', 'production')) {
			$conditions[] = $hasFqn ? '(p.fqn IS NULL AND r.id = p.production)' : 'r.id = p.production';
		}

		return '(SELECT r.fqn FROM `'.$base.'`.`structureProduction` p'
			.' LEFT JOIN `'.$base.'`.`referenceProduction` r ON '.implode(' OR ', $conditions)
			.' WHERE p.structure = s.id AND p.status = \'active\' ORDER BY p.id LIMIT 1)';

	}

};
?>
