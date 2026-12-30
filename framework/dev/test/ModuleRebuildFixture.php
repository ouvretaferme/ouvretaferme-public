<?php
/**
 * `ModuleRebuildTest` reconstruit la table de ce module, qui n'est celui d'aucun package : le test rattache
 * `moduleRebuild` à une base à lui et pose les propriétés de chaque cas. Ce fichier est chargé par `require_once` depuis
 * `ModuleRebuild.t.php`, le lanceur ne prenant que les `.t.php`.
 */
namespace moduleRebuild;

class LineModel extends \ModuleModel {

	/** @var array<string, array> Les propriétés que porte la prochaine instance, en plus de `id` */
	public static array $declared = [];

	/** @var array<int, string[]> Ses index */
	public static array $indexes = [];

	/** Le nombre de tables d'un module découpé, NULL quand il ne l'est pas */
	public static ?int $tables = NULL;

	/** La table découpée dont la création échoue, comptée depuis 0 : celles d'avant sont alors créées */
	public static ?int $failing = NULL;

	protected string $module = 'moduleRebuild\Line';
	protected string $package = 'moduleRebuild';
	protected string $table = 'moduleRebuildLine';

	public function __construct() {

		parent::__construct();

		$this->properties = ['id' => ['serial32', 'cast' => 'int']] + self::$declared;
		$this->propertiesList = array_keys($this->properties);
		$this->indexConstraints = self::$indexes;

		if(self::$tables !== NULL) {
			$this->splitMode = 'sequence';
			$this->split = self::$tables;
		}

	}

	/** Lu par `ModuleAdministration` juste avant la création de chaque table d'un module découpé */
	#[\Override]
	public function getSplit() {

		if(self::$failing !== NULL and self::$failing-- === 0) {
			throw new \Exception('création refusée');
		}

		return parent::getSplit();

	}

}
?>
