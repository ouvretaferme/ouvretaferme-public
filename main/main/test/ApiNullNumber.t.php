<?php
namespace main;

/** Les listes de propriétés que le générateur de la référence établit, protégées dans `\dev\ApiDocLib`. */
class ApiNullNumberProbe extends \dev\ApiDocLib {

	/** Le module que la ressource écrit, qui n'est pas toujours sa classe : `compositionItem` écrit un `selling\Item`. */
	public static function getModule(\Api $instance): string {
		return self::getElementForClass($instance::class)['module'];
	}

	/** Par geste, les propriétés que la ressource accepte, toutes branches réunies, NULL quand elles ne s'établissent pas. */
	public static function getWritable(\dev\ModuleLib $libModule, \Api $instance, string $module): array {

		$routeInfo = self::getRouteInfoForClass($instance::class);
		$schema = self::getSchema($libModule, $module);
		$fields = self::getObjectFields(self::getElementForClass($instance::class));

		$writable = [];

		foreach(['create' => 'getPropertiesCreate', 'update' => 'getPropertiesUpdate'] as $gesture => $method) {

			if($routeInfo[$gesture] !== NULL) {
				$writable[$gesture] = self::getWritableProperties($instance, $module, $method, $schema, $fields, $libModule);
			}

		}

		return $writable;

	}

	/** Une requête qui n'envoie qu'une propriété, sur un élément dont toutes les colonnes sont à NULL. */
	public static function getData(\dev\ModuleLib $libModule, string $module, string $property, mixed $value): \ApiData {

		$data = self::getProbeData($module);
		$data->e = new $module(self::getBlankValues($module, $libModule));
		$data->body = ['properties' => [$property], $property => $value];

		return $data;

	}

}

/**
 * Une écriture de l'API refuse `null` sur un nombre qui n'est pas nullable, au lieu d'écrire 0.
 *
 * `ModuleModel::cast()` fait de NULL un 0 sur une colonne non nullable, et le contrôle du schéma accepte ce 0 quand la
 * colonne l'admet. Un client qui envoyait `price: null` à `PUT customerPrice/{id}` recevait 200, et son client achetait
 * ensuite le produit à 0 €.
 *
 * Le parcours lit chaque ressource exposée et chaque propriété que sa création ou sa modification accepte, telles que
 * la référence les publie, et garde les nombres que leur colonne dit non nullables. Il donne `null` à la conversion de
 * la route (`Api::convertProperties()`), puis au cast et au contrôle du schéma. Rien ne s'écrit en base.
 *
 * Un nombre où `null` a un sens se déclare `nullable` dans `apiFields()`, avec la description de ce sens : la surface
 * d'un jardin tracé se calcule sur son contour. Il n'est pas jugé ici, et une étape du module refuse `null` là où rien
 * ne se calcule.
 *
 * Ce que le parcours ne voit pas : une route posée à la main (`requestPost()`), les listes de UNESTABLISHED, une
 * propriété sans colonne, un nombre dans une part de liste, un module privé (`MainSetting::isExportPrivate()`), que la
 * copie publique n'a pas. Les étapes de `properties()` ne sont pas jouées : une étape
 * peut encore refuser ce que le parcours dit accepté. Une route qui donne le corps à `build()` sans
 * `convertProperties()` est jugée par une conversion qu'elle n'appelle pas : `legalCategory`, à la création de
 * `financialYear`, n'est refusé que par sa borne. `\dev\ApiWriteTourTest` n'envoie `null` qu'aux booléens, il ne
 * comble donc aucun de ces manques.
 *
 * Lancement : dev/test package=main file=ApiNullNumber
 */
class ApiNullNumberTest extends \Test {

	/**
	 * Les ressources dont la liste dépend d'un état qu'un élément vide ne porte pas. Aucune n'ouvre de nombre non
	 * nullable, d'après la lecture de leur Lib.
	 */
	const UNESTABLISHED = [
		'create account\Account',
		'create bank\BankAccount', 'update bank\BankAccount',
		'create cash\Register', 'update cash\Register',
		'create learning\Block', 'update learning\Block',
		'update shop\Share',
	];

	/**
	 * Les nombres et les booléens que leur colonne dit non nullables et que `apiFields()` déclare `nullable`, avec le
	 * sens de `null`. Cette déclaration lève le refus de `null` à l'écriture : une étape du module calcule la valeur, ou
	 * refuse `null` là où rien ne se calcule. Une propriété en lecture seule n'y est que pour ce que rend la route, et
	 * demande une telle étape le jour où elle s'ouvre à l'écriture.
	 */
	const NULLABLE = [
		'map\Plot.area' => "la surface se calcule sur le contour du jardin, ou sur les dimensions de l'abri",
		'map\Zone.area' => 'la surface se calcule sur le contour de la parcelle',
		'proof\Proof.vatAutoLiquidation' => "en lecture seule, la nature du justificatif n'a pas de TVA",
		'selling\Item.unitPrice' => "le prix se calcule d'après le montant et la quantité, sous le cadenas `unit-price` et hors d'un marché",
	];

	/** Les nombres jugés, sous la forme « geste ressource.propriété », et ceux d'entre eux où `null` passe. */
	private array $judged = [];
	private array $accepted = [];

	private array $unestablished = [];

	/** Les nombres et les booléens non nullables que `apiFields()` déclare `nullable`, sous la forme « module.propriété ». */
	private array $nullable = [];

	public function init(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$version = \api\ApiSetting::getVersionLatest();
		$fields = \dev\ApiUi::getFields();

		\ApiRoute::getDeclaredRoutes($version);

		foreach(\dev\ApiDocLib::getExposedModules() as $class) {

			$apiClass = $class.'_'.str_replace('.', '_', $version).'Api';

			// La copie publique n'a pas les modules privés : le parcours les saute comme elle
			if(\main\MainSetting::isExportPrivate(substr(new \ReflectionClass($apiClass)->getFileName(), strlen(LIME_DIRECTORY) + 1))) {
				continue;
			}

			$instance = new $apiClass();
			$module = ApiNullNumberProbe::getModule($instance);

			foreach($fields[$module] ?? [] as $property => $field) {
				if(($field['nullable'] ?? FALSE) === TRUE and $this->isNotNull($module, $property, ['bool', 'int', 'float'])) {
					$this->nullable[$module.'.'.$property] = TRUE;
				}
			}

			foreach(ApiNullNumberProbe::getWritable($libModule, $instance, $module) as $gesture => $properties) {

				if($properties === NULL) {
					$this->unestablished[] = $gesture.' '.$class;
					continue;
				}

				foreach($properties as $property) {

					if(
						$this->isNotNull($module, $property, ['int', 'float']) === FALSE or
						($fields[$module][$property]['nullable'] ?? FALSE) === TRUE
					) {
						continue;
					}

					$key = $gesture.' '.$class.'.'.$property;

					$this->judged[] = $key;

					$data = ApiNullNumberProbe::getData($libModule, $module, $property, NULL);

					if($this->isAccepted($instance, $data, $property, $gesture)) {
						$this->accepted[] = $key;
					}

				}

			}

		}

	}

	private function isNotNull(string $module, string $property, array $casts): bool {

		$model = $module::model();

		return (
			$model->hasProperty($property) and
			$model->isPropertyNull($property) === FALSE and
			in_array($model->getProperty($property)['cast'], $casts, TRUE)
		);

	}

	private function isAccepted(\Api $instance, \ApiData $data, string $property, string $gesture): bool {

		$fw = new \FailWatch();

		$value = $instance->convertProperties($data, [$property], new \PropertyList($gesture, 'api'))[$property];

		if($fw->ko()) {
			return FALSE;
		}

		$model = $data->module::model();
		$model->cast($property, $value);

		return $model->check($property, $value);

	}

	/** Le parcours trouve le nombre du signalement, et un nombre que sa borne protège n'y passe pas pour accepté. */
	public function testReach(): void {

		$this->assertTrue(in_array('update selling\Grid.price', $this->judged, TRUE), 'le prix personnalisé est jugé');
		$this->assertTrue(in_array('update toolbox\WaterMeter.digits', $this->judged, TRUE), 'les chiffres d\'un compteur sont jugés');
		$this->assertFalse(in_array('update toolbox\WaterMeter.digits', $this->accepted, TRUE), 'leur borne refuse 0');

	}

	public function testNullRefused(): void {

		$this->assertEquals([], $this->accepted, 'null écrit 0 au lieu d\'être refusé. Si null a un sens, déclarer la propriété nullable dans apiFields() et décrire ce sens');

	}

	/** Déclarer un nombre ou un booléen `nullable` retire le refus de `null` : chaque déclaration dit ici ce que `null` veut dire. */
	public function testNullableDeclared(): void {

		$this->assertEquals([], array_keys(array_diff_key($this->nullable, self::NULLABLE)), 'nombre ou booléen déclaré nullable dans apiFields() alors que sa colonne ne l\'est pas : null y écrit 0 ou FALSE si aucune étape ne le calcule. Le porter dans NULLABLE avec le sens de null, ou retirer la déclaration');
		$this->assertEquals([], array_keys(array_diff_key(self::NULLABLE, $this->nullable)), 'déclarés dans NULLABLE, mais apiFields() ne les dit plus nullables ou leur colonne l\'est devenue : retirer l\'entrée');

	}

	public function testEstablished(): void {

		$this->assertEquals([], array_values(array_diff($this->unestablished, self::UNESTABLISHED)), 'liste de propriétés non établie, ses nombres ne sont pas jugés : les lire, puis la déclarer dans UNESTABLISHED');
		$this->assertEquals([], array_values(array_diff(self::UNESTABLISHED, $this->unestablished)), 'déclarés dans UNESTABLISHED, mais leur liste s\'établit : retirer l\'entrée');

	}

}
?>
