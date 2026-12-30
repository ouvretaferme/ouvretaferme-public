<?php
namespace structure;

class Production extends ProductionElement {

	// Les domaines dans l'ordre où l'écran les range, « Autre production » à part.
	const DOMAINS = [\reference\Production::CROP, \reference\Production::ANIMAL, \reference\Production::CRAFT];

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canWrite();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	/**
	 * Écrire les productions de la structure, un réglage, demande d'administrer la structure
	 * (`Structure::canAdminister()`) : à l'écran, cela revient à `canWrite()`, et sous un jeton de l'API, qui gère y
	 * garde la gestion sans l'administration (décidé le 2026-11-30). Les routes d'écriture de l'API ajoutent ce droit
	 * au geste.
	 */
	public function canAdminister(): bool {

		$this->expects(['structure']);
		return $this['structure']->canAdminister();

	}

	/**
	 * Les métiers du référentiel (`reference\Production`), dans l'ordre de l'écran des ateliers.
	 *
	 * @return string[]
	 */
	public static function getAll(): array {
		return \reference\ProductionLib::getAll()->getKeys();
	}

	/**
	 * Les ids des métiers du référentiel, dans l'ordre de l'écran des ateliers.
	 *
	 * @return int[]
	 */
	public static function getIds(): array {
		return \reference\ProductionLib::getAll()->getIds();
	}

	/**
	 * @param int[] $ids
	 * @return string[] Les fqn de ces métiers, dans le même ordre
	 */
	public static function getFqnsByIds(array $ids): array {
		return \reference\ProductionLib::getFqnsByIds($ids);
	}

	/**
	 * L'atelier du référentiel que cite `production`, lu dans la liste en cache de `reference\ProductionLib::getAll()`
	 * plutôt que par une requête, puisqu'un écran lit chaque atelier de chaque ferme qu'il montre. Vide quand la colonne
	 * l'est.
	 */
	public function getReference(): \reference\Production {

		$this->expects(['production']);

		return \reference\ProductionLib::getAll()->findById($this['production'], default: new \reference\Production());

	}

	/**
	 * @param string $domain Une valeur de `reference\Production::$domain`
	 */
	public function isDomain(string $domain): bool {

		$eProductionReference = $this->getReference();

		return (
			$eProductionReference->notEmpty() and
			$eProductionReference['domain'] === $domain
		);

	}

	/**
	 * Le nom de chaque métier, indexé par son fqn.
	 *
	 * @return array<string, string>
	 */
	public static function getNames(): array {

		$names = [];

		foreach(\reference\ProductionLib::getAll() as $fqn => $eProduction) {
			$names[$fqn] = $eProduction['name'];
		}

		return $names;

	}

	/**
	 * Le nom de chaque métier, indexé par son id.
	 *
	 * @return array<int, string>
	 */
	public static function getNamesById(): array {
		return \reference\ProductionLib::getAll()->getColumn('name', 'id');
	}

	/**
	 * @param string $domain Une valeur de `reference\Production::$domain`
	 * @return string[]
	 */
	public static function getByDomain(string $domain): array {
		return \reference\ProductionLib::getAll()->find(fn(\reference\Production $eProduction) => $eProduction['domain'] === $domain)->getKeys();
	}

	/**
	 * @param string $domain Une valeur de `reference\Production::$domain`
	 * @return int[]
	 */
	public static function getIdsByDomain(string $domain): array {
		return \reference\ProductionLib::getAll()->find(fn(\reference\Production $eProduction) => $eProduction['domain'] === $domain)->getIds();
	}

	/**
	 * Les métiers auxquels un champ s'applique.
	 *
	 * `match` sans `default` : une clé inconnue échoue franchement. La forme précédente rendait
	 * `NULL` sur un warning, et `in_array($fqn, NULL)` est une fatale depuis PHP 8.4 — en ajax,
	 * le warning avait déjà cassé le JSON avant qu'elle ne survienne. Les trois champs qui
	 * valaient `NULL` valent la liste complète : ils s'appliquent à tous les métiers.
	 */
	public static function getOptions(string $option): array {

		return match($option) {

			'description', 'startedAt', 'organic' => self::getAll(),

			'area' => ['maraichage', 'legume', 'arboriculture', 'grande-culture', 'vigne', 'petit-fruit', 'fleur', 'semence', 'ppam'],
			'areaGreenhouse' => ['maraichage', 'legume', 'petit-fruit', 'fleur', 'semence', 'ppam'],
			'mechanisation' => ['maraichage', 'fleur', 'semence', 'ppam'],

			'systemFarming' => array_merge(self::getByDomain(\reference\Production::CROP), self::getByDomain(\reference\Production::ANIMAL))

		};

	}

	public function acceptOption(string $option): bool {
		return in_array($this['fqn'], self::getOptions($option), TRUE);
	}

	public static function properties(\PropertyList $l): void {

		$l->property('fqn')
			->replaceCheck(function(?string $fqn): bool {

				// fqn est un text8 côté schéma, mais c'est un vocabulaire fermé : hors de cette liste,
				// acceptOption() renvoie FALSE partout et l'atelier perd silencieusement ses champs.
				return in_array($fqn, self::getAll(), TRUE);

			});

		$l->property('area')
			->addAfterCast('option', function(?float &$area, \PropertyList $l) {

				// acceptOption() lit fqn : sans lui, rien à décider.
				$l->skipIfInvalid('fqn');

				if($this->acceptOption('area') === FALSE) {
					$area = NULL;
				}

				return TRUE;

			})
			->refuseReplaced();

		$l->property('areaGreenhouse')
			->addAfterCast('option', function(?int &$area, \PropertyList $l) {

				$l->skipIfInvalid('fqn');

				if($this->acceptOption('areaGreenhouse') === FALSE) {
					$area = NULL;
				}

				return TRUE;

			})
			->refuseReplaced();

	}

}
?>