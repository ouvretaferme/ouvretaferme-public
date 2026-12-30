<?php
namespace dev;

/** Les sondes que le générateur garde protégées. */
class ApiClosedBodyProbe extends ApiDocLib {

	public static function getElements(string $module, ModuleLib $libModule): array {

		$apiClass = $module.'_0_1betaApi';
		$fields = class_exists($apiClass) ? self::getObjectFields(self::getElementForClass($apiClass)) : [];

		return self::getProbeElements($module, self::getSchema($libModule, $module), $fields, $libModule);

	}

}

/**
 * Le corps qu'une création publie est celui que sa route lit : un champ publié qu'elle ne lit pas se perd derrière un 201,
 * et un champ qu'elle écrit sans que la référence le publie reste inconnu du client. L'appel ne montre ni l'un ni l'autre,
 * la garde laissant passer un champ construit comme un champ publié (`ModuleApi::validateBodyProperties()`).
 *
 * Les routes se lisent dans celles que l'API déclare : une création qui publie son corps entre dans ce test sans y être
 * nommée. Sa liste est jouée sur les sondes du générateur, posées sur l'élément neuf de la route. Une branche qu'aucune
 * sonde n'atteint demande son élément dans `getElements()`. Si ses champs sont publiés, le test rougit sans lui ; s'ils ne
 * le sont pas, rien ici ne le dit.
 *
 * Lancement : dev/test package=dev file=ApiClosedBody
 */
class ApiClosedBodyTest extends ApiTest {

	/** Les champs construits que `load()` pose lui-même, et que la référence n'a donc pas à publier. */
	const SET_BY_ROUTE = [
		'POST composition' => ['customer'],
	];

	/**
	 * Les champs que `load()` lit dans le corps, hors de la liste de création. `getPropertiesBody()` ne déclare que ceux
	 * que la ressource ne connaît pas.
	 */
	const READ_BY_ROUTE = [
		'POST composition' => ['product'],
		'POST invoice' => ['customer'],
	];

	protected function getTransactionModel(): \ModuleModel {
		return new \selling\SaleModel();
	}

	public function testThePublishedBodyIsWhatTheCreationReads(): void {

		\ApiRoute::getDeclaredRoutes(\api\ApiSetting::getVersionLatest());

		$libModule = new ModuleLib();
		$libModule->load();

		$creations = [];

		foreach(new \ReflectionProperty('Api', 'routes')->getValue()['POST'] as $routeInfo) {

			$route = 'POST '.$routeInfo['requestRoute'];
			$body = \ModuleApi::getRoutesPublished()[$route]['body']['properties'] ?? NULL;

			if($routeInfo['declaredBy'] !== 'create' or $body === NULL) {
				continue;
			}

			$creations[] = $route;

			$data = new \ApiData($routeInfo, new \api\AccessToken());
			$data->eStructure = $this->eStructure;
			$data->e = $data->api->getNewElement($data);
			$data->module = get_class($data->e);

			$read = [
				...$this->getBuilt($route, $data, $libModule),
				...$data->api->getPropertiesBody($data),
				...(self::READ_BY_ROUTE[$route] ?? [])
			];

			$this->assertEquals(self::SET_BY_ROUTE[$route] ?? [], array_values(array_diff($read, array_keys($body))), $route.' : champs lus que la référence ne publie pas');
			$this->assertEquals([], array_values(array_diff(array_keys($body), $read)), $route.' : champs publiés que la route ne lit pas');

		}

		$this->assertTrue(in_array('POST composition', $creations, TRUE), 'les créations qui publient leur corps sont trouvées : '.implode(', ', $creations));
		$this->assertEquals([], array_values(array_diff(array_keys(self::SET_BY_ROUTE + self::READ_BY_ROUTE), $creations)), 'routes à retirer de SET_BY_ROUTE ou de READ_BY_ROUTE');

	}

	/**
	 * Une création dont les champs dépendent de l'élément n'a pas de liste à comparer au corps : la garde des routes qui
	 * s'écrivent elles-mêmes (`ModuleApi::validateCreateBody()`) le dit au développeur, au lieu de refuser chaque champ.
	 */
	public function testTheGuardOfAnOpenBodyNamesTheRoute(): void {

		\ApiRoute::getDeclaredRoutes(\api\ApiSetting::getVersionLatest());

		$data = new \ApiData(new \ReflectionProperty('Api', 'routes')->getValue()['POST']['customer'], new \api\AccessToken());
		$data->eStructure = $this->eStructure;
		$data->e = $data->api->getNewElement($data);
		$data->module = get_class($data->e);
		$data->body = [];

		$message = NULL;

		try {
			new \ReflectionMethod(\ModuleApi::class, 'validateCreateBody')->invoke($data->api, $data);
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue($message !== NULL and str_starts_with($message, 'POST customer has no fixed list'), 'la garde nomme la route : '.json_encode($message));

	}

	/** L'union de ce que la liste de création ouvre aux éléments que la route peut construire. */
	private function getBuilt(string $route, \ApiData $data, ModuleLib $libModule): array {

		$properties = $data->api->getPropertiesCreate($data);

		if(is_closure($properties) === FALSE) {
			return $properties;
		}

		$new = array_filter($data->e->getArrayCopy(), fn(mixed $value): bool => ($value instanceof \Element) ? $value->notEmpty() : $value !== NULL);
		$built = [];

		foreach([...ApiClosedBodyProbe::getElements($data->module, $libModule), ...$this->getElements($route, $data)] as $e) {

			// Une sonde incomplète fait échouer la liste, qui lit des champs qu'elle ne porte pas
			set_error_handler(fn(int $level, string $message, string $file, int $line) => throw new \ErrorException($message, 0, $level, $file, $line));

			try {
				$built = [...$built, ...$properties->call($data->api, $e->merge($new))];
			} catch(\Throwable) {
				continue;
			} finally {
				restore_error_handler();
			}

		}

		return array_values(array_unique($built));

	}

	/** Les éléments d'une branche que les sondes n'atteignent pas, parce qu'elle demande plusieurs conditions à la fois. */
	private function getElements(string $route, \ApiData $data): array {

		return match($route) {
			// Les deux adresses de facturation électronique : un professionnel en France, avec un SIRET
			'POST invoice', 'POST invoice/deposit' => [new \selling\Invoice([
				'customer' => new \selling\Customer([
					'type' => \selling\Customer::PRO,
					'siret' => '00000005900014',
					'invoiceCountry' => $data->eStructure['legalCountry'],
				])
			])],
			default => []
		};

	}

}
