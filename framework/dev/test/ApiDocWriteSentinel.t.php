<?php
namespace dev;

/**
 * Ce qu'un client de l'API ne peut pas deviner sans lire le code, relevé dans les sources.
 *
 * **De quoi c'est l'inventaire.** Trois règles, les deux premières nées du signalement d'un intégrateur
 * sur le bac à sable le 25/11 :
 *
 * - `routeMessage` : les refus qu'une route lève par `new \ApiException()` sans arguments. Leur message
 *   sort tel qu'écrit dans la route, en anglais (`ApiException::getOutputMessage()`, framework/core/Api.php),
 *   là où les refus de `build()` et du socle sortent en français. « Missing customer » sur POST invoice et
 *   « Unknown plant » sur POST sequence en sont venus. Un code dont une route du fichier déclare la raison
 *   (`precondition`) sort sous cette raison, et n'est plus relevé.
 * - `writeShape` : les champs d'écriture que la spécification publie sans type, en objet sans propriétés ou
 *   en liste sans type d'élément (\dev\ApiDocLib::buildOpenApiSpec()). Le client n'y lit pas la forme
 *   attendue, et l'apprend par le refus.
 * - `bodyField` : les champs que le source d'une ressource lit dans le corps de la requête, et qu'aucun corps
 *   publié de cette ressource ne nomme. Obligatoire, le champ s'apprend par un refus (`sale` sur
 *   POST saleItem) ; facultatif, il ne s'apprend pas.
 *
 * **Ce que `bodyField` ne voit pas** : un corps passé entier à une méthode ou à un Lib
 * (`ItemLib::buildFromInput($data->e, $data->body)`) ou recopié dans une variable, un nom de champ tenu par
 * une variable (`foreach(['tasks', 'user'] as $property)`), une propriété que `build()` attend et que la
 * référence omet, et un champ publié sur une route de la ressource mais lu par une autre. Le tour des routes
 * d'écriture n'en rattrape que les champs obligatoires dont le refus commence par `missing_`. Une ressource
 * hors de la référence (`const DOCUMENTED = FALSE`) n'est pas lue.
 *
 * Une quatrième règle n'a pas d'inventaire (`testBodyDepth()`) : un envoi écrit d'après la référence ne passe pas la
 * profondeur que le socle accepte (`\ApiRoute::BODY_DEPTH`), qui le refuserait en `body_too_deep`. Un champ de
 * `WRITE_SHAPE` ou un objet libre n'y compte que pour un niveau ; le réglage d'un bloc, que la référence ne décrit qu'en partie,
 * a son envoi dans `learning:TutorialApi`.
 *
 * Le source fait foi : un refus relevé se traduit et un champ relevé se décrit dans `apiFields()` de
 * l'observateur `ui/Dev.o.php` de son package, ou dans le `body` de sa route, dans `apiRoutes()`. La
 * déclaration ne fait que baisser. Le tour des routes d'écriture (ApiWriteTourTest) éprouve les mêmes
 * routes en les appelant.
 *
 * Lancement : dev/test package=dev file=ApiDocWriteSentinel
 */
class ApiDocWriteSentinelTest extends SentinelTest {

	/**
	 * Les refus en anglais le 25/11, un par code et par fichier, avec le message qu'ils rendent. Leur
	 * traduction passe par le cadriciel : `getOutputMessage()` ne cherche l'entrée `Api::<code>` de
	 * framework/api/ui/Alert.u.php que pour une exception levée avec des arguments.
	 */
	const ROUTE_MESSAGE = [
		'accounting/invoicing/api/Invoicing_0_1beta.a.php:accept_pdp' => '« Electronic invoicing is not enabled »',
		'accounting/proof/api/Proof_0_1beta.a.php:missing_file_name' => '« Missing fileName »',
		'accounting/proof/api/Proof_0_1beta.a.php:missing_content' => '« Missing content »',
		'base/hr/api/Presence_0_1beta.a.php:hr_closed' => 'garde jamais levée, sans phrase : l\'API d\'un producteur ou d\'une boutique demande la même offre que la RH (ApiData::authorized(), acceptFeature(FEATURE_API)), et un groupe n\'a aucune période de présence (Teammate::acceptCreate() exige un producteur)',
		'base/hr/api/WorkingTime_0_1beta.a.php:time_zero' => '« A working time can not be zero »',
		'base/product/api/Product_0_1beta.a.php:missing_content' => '« Missing content »',
		'base/product/api/Product_0_1beta.a.php:missing_quantity' => '« Missing quantity »',
		'base/product/api/Product_0_1beta.a.php:unknown_sign' => '« Unknown sign »',
		'base/structure/api/Configuration_0_1beta.a.php:not_found' => '« Not found »',
		'base/structure/api/System_0_1beta.a.php:not_found' => '« Not found »',
		'commercialisation/selling/api/CompositionItem_0_1beta.a.php:missing_composition' => '« Missing composition »',
		'commercialisation/selling/api/CompositionItem_0_1beta.a.php:unknown_composition' => '« Unknown composition »',
		'commercialisation/selling/api/Composition_0_1beta.a.php:missing_product' => '« Missing product »',
		'commercialisation/selling/api/Composition_0_1beta.a.php:unknown_product' => '« Unknown product »',
		'commercialisation/selling/api/Configuration_0_1beta.a.php:not_found' => '« Not found »',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:sale_inconsistency' => '« Sale inconsistency »',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:missing_customer' => '« Missing customer »',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:unknown_customer' => '« Unknown customer »',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:missing_payment' => '« Missing payment »',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:unknown_payment' => '« Unknown payment »',
		'commercialisation/selling/api/Item_0_1beta.a.php:missing_sale' => '« Missing sale »',
		'commercialisation/selling/api/Item_0_1beta.a.php:unknown_sale' => '« Unknown sale »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:missing_market' => '« Missing market »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:unknown_market' => '« Unknown market »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:market_device_not_allowed' => '« Only the person who took this service, or an administrator, can return it »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:market_device_lost_not_allowed' => '« Only a person who manages the structure can declare a device lost »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:invalid_replace' => '« Name the sale by sale or by sequence, and the methods from and to, as integers » ou « The replacement is not valid »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:market_device_not_owner' => '« This service has been taken by another user »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:unknown_sale' => '« Unknown sale »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:payment_method_changed' => '« No payment of this sale has this method, it has been changed »',
		'commercialisation/selling/api/MarketDevice_0_1beta.a.php:market_device_retry' => '« Deadlock, send it again after a pause »',
		'commercialisation/selling/api/MarketSaleItem_0_1beta.a.php:missing_sale' => '« Missing sale »',
		'commercialisation/selling/api/MarketSaleItem_0_1beta.a.php:unknown_sale' => '« Unknown sale »',
		'commercialisation/selling/api/MarketSaleItem_0_1beta.a.php:unknown_parent' => '« Unknown parent item »',
		'commercialisation/selling/api/MarketSaleItem_0_1beta.a.php:not_found' => '« Not found »',
		'commercialisation/selling/api/MarketSaleUnsealed_0_1beta.a.php:missing_market' => '« Missing market »',
		'commercialisation/selling/api/MarketSaleUnsealed_0_1beta.a.php:unknown_market' => '« Unknown market »',
		'commercialisation/selling/api/MarketSaleUnsealed_0_1beta.a.php:unsealed_key_conflict' => '« This key has been declared with another sale »',
		'commercialisation/selling/api/MarketSaleUnsealed_0_1beta.a.php:unsealed_not_owner' => '« This sale has been declared by another user »',
		'commercialisation/selling/api/MarketSaleUnsealed_0_1beta.a.php:unsealed_already_resumed' => '« This declared sale has been added to the market »',
		'commercialisation/selling/api/MarketSaleUnsealed_0_1beta.a.php:unknown_unsealed' => '« Unknown declared sale »',
		'commercialisation/selling/api/MarketSale_0_1beta.a.php:missing_market' => '« Missing market »',
		'commercialisation/selling/api/MarketSale_0_1beta.a.php:unknown_market' => '« Unknown market »',
		'commercialisation/selling/api/MarketSale_0_1beta.a.php:market_device_not_owner' => '« This service has been taken by another user »',
		'commercialisation/selling/api/MarketSale_0_1beta.a.php:market_sale_not_created' => '« Sale not created, send it again »',
		'commercialisation/selling/api/MarketSale_0_1beta.a.php:unknown_method' => '« Unknown payment method »',
		'commercialisation/selling/api/MarketSale_0_1beta.a.php:invalid_requested_at' => '« Missing or invalid requestedAt »',
		'commercialisation/selling/api/Market_0_1beta.a.php:invalid_market_devices' => '« marketDevices must be a list of integers »',
		'commercialisation/selling/api/Market_0_1beta.a.php:missing_prices' => '« Missing prices »',
		'commercialisation/selling/api/Market_0_1beta.a.php:unknown_item' => '« Unknown item <id> », relevé le 06/12 par le motif concaténé',
		'commercialisation/selling/api/Sale_0_1beta.a.php:missing_customer' => '« Missing customer »',
		'commercialisation/shop/api/Date_0_1beta.a.php:missing_shop' => '« Missing shop »',
		'commercialisation/shop/api/Date_0_1beta.a.php:unknown_shop' => '« Unknown shop »',
		'commercialisation/shop/api/Date_0_1beta.a.php:accept_read' => '« Only the structure that holds the shop can list the sales of a date »',
		'commercialisation/shop/api/Department_0_1beta.a.php:missing_shop' => '« Missing shop »',
		'commercialisation/shop/api/Department_0_1beta.a.php:unknown_shop' => '« Unknown shop »',
		'commercialisation/shop/api/Point_0_1beta.a.php:invalid_type' => '« Missing or unknown type »',
		'commercialisation/shop/api/Range_0_1beta.a.php:missing_shop' => '« Missing shop »',
		'commercialisation/shop/api/Range_0_1beta.a.php:unknown_shop' => '« Unknown shop »',
		'commercialisation/shop/api/Shop_0_1beta.a.php:accept_read' => '« This shop belongs to another structure »',
		'commercialisation/shop/api/Shop_0_1beta.a.php:accept_update' => '« This shop belongs to another structure »',
		'main/learning/api/Block_0_1beta.a.php:unknown_lesson' => '« Unknown lesson »',
		'main/learning/api/Block_0_1beta.a.php:unknown_parent' => '« Unknown parent »',
		'main/learning/api/Block_0_1beta.a.php:missing_content' => '« Missing content »',
		'main/learning/api/Course_0_1beta.a.php:not_found' => '« Not found »',
		'main/learning/api/Question_0_1beta.a.php:unknown_lesson' => '« Unknown lesson »',
		'production/aid/api/Aid_0_1beta.a.php:not_found' => '« Not found »',
		'crop/plant/api/Plant_0_1beta.a.php:missing_content' => '« Missing content »',
		'crop/sequence/api/Crop_0_1beta.a.php:missing_sequence' => '« Missing sequence »',
		'crop/sequence/api/Crop_0_1beta.a.php:unknown_sequence' => '« Unknown sequence »',
		'crop/sequence/api/Flow_0_1beta.a.php:missing_sequence' => '« Missing sequence »',
		'crop/sequence/api/Flow_0_1beta.a.php:unknown_sequence' => '« Unknown sequence »',
		'crop/sequence/api/Flow_0_1beta.a.php:unknown_crop' => '« Unknown crop »',
		'crop/sequence/api/Sequence_0_1beta.a.php:unknown_plant' => '« Unknown plant »',
		'crop/sequence/api/Sequence_0_1beta.a.php:missing_plantsList' => '« Missing plantsList », relevé le 06/12 par le motif étendu aux codes en camelCase',
		'crop/series/api/Series_0_1beta.a.php:not_found' => '« Bed not found »',
		'crop/series/api/Task_0_1beta.a.php:unknown_status' => '« Unknown status »',
		'crop/series/api/Task_0_1beta.a.php:unknown_category' => '« Unknown category »',
		'crop/series/api/Task_0_1beta.a.php:unknown_series' => '« Unknown series »',
		'crop/series/api/Task_0_1beta.a.php:unknown_cultivation' => '« Unknown cultivation »',
		'crop/series/api/Task_0_1beta.a.php:missing_*' => '« Missing quantity », « Missing date », « Missing status » ou « Missing category », deux levées, relevé le 06/12 par le motif concaténé',
		'crop/series/api/Timesheet_0_1beta.a.php:unknown_distribution' => '« Unknown distribution »',
		'crop/series/api/Timesheet_0_1beta.a.php:unknown_task' => '« Unknown task »',
		'crop/series/api/Timesheet_0_1beta.a.php:missing_task' => '« Missing task »',
		'crop/series/api/Timesheet_0_1beta.a.php:missing_user' => '« Missing user »',
		'crop/series/api/Timesheet_0_1beta.a.php:unknown_user' => '« Unknown user »',
		'crop/series/api/Timesheet_0_1beta.a.php:missing_*' => '« Missing tasks », « Missing user », « Missing date » ou « Missing time », relevé le 06/12 par le motif concaténé',
		'production/work/api/Tool_0_1beta.a.php:missing_content' => '« Missing content »',
	];

	/**
	 * Les champs d'écriture publiés sans forme documentée, avec ce qui manque à la référence. La liste est vide et le
	 * reste : un champ neuf ne s'y déclare pas, sa forme se décrit dans `apiFields()`.
	 */
	const WRITE_SHAPE = [];

	/**
	 * Les champs lus et non publiés le 25/12, un par champ et par fichier, avec ce que la route en fait.
	 */
	const BODY_FIELD = [
		'accounting/cash/api/Register_0_1beta.a.php:closing' => 'lu pour être refusé, l\'ancien champ ne se publie pas',
		'accounting/cash/api/Register_0_1beta.a.php:feeAccountNumber' => 'le corps publié est un objet libre, sans aucun champ',
	];

	/**
	 * Une exception levée sans arguments. Le message comme le code peuvent se construire par
	 * concaténation (`'Missing '.$property`, `'missing_'.$property`), d'un texte ou d'une expression qui
	 * n'a d'autre virgule que celles de ses parenthèses (`var_export($id, TRUE)`) : la première forme
	 * du motif ne lisait qu'un message écrit d'un seul texte et un code en minuscules, et neuf refus en
	 * anglais lui échappaient le 06/12, huit concaténés et `missing_plantsList`. Le second groupe capte
	 * la suite d'un code concaténé.
	 */
	const ROUTE_MESSAGE_PATTERN = "/new \\\\?\\w*ApiException\\(\\s*".self::ROUTE_MESSAGE_TEXT."(?:\\s*\\.\\s*(?:".self::ROUTE_MESSAGE_TEXT."|".self::ROUTE_MESSAGE_EXPRESSION."))*\\s*,\\s*'([a-zA-Z_]+)'((?:\\s*\\.\\s*(?:".self::ROUTE_MESSAGE_TEXT."|".self::ROUTE_MESSAGE_EXPRESSION."))*)\\s*(?:,\\s*\\d+\\s*)?\\)/";
	const ROUTE_MESSAGE_TEXT = "'(?:[^'\\\\]|\\\\.)*'";
	const ROUTE_MESSAGE_EXPRESSION = "[\\$\\w\\\\:>-]+(?:\\([^()]*\\))?";

	private array $spec;

	public function init() {

		$declared = self::getDeclaredReasons();

		$libModule = new ModuleLib();
		$libModule->load();

		$this->spec = ApiDocLib::buildOpenApiSpec(ApiDocLib::getDocumentedModules(), $libModule);

		$published = self::getPublishedFields($this->spec);

		foreach(SentinelLib::getFiles('.a.php') as $file => $path) {

			$code = file_get_contents($path);

			foreach(self::findRouteMessages($code) as $key => $line) {

				if(self::isDeclared($key, $declared[$file] ?? []) === FALSE) {
					$this->addFoundKey('routeMessage', $file, $key, $line);
				}

			}

			// Une ressource sans route d'écriture publiée n'a pas de corps à comparer
			if(isset($published[$file])) {

				foreach(array_diff_key(self::findBodyFields($code), $published[$file]) as $field => $line) {
					$this->addFoundKey('bodyField', $file, $field, $line);
				}

			}

		}

	}

	/** Le fichier d'une ressource, depuis la racine. */
	private static function getFile(string $class): string {
		return substr(new \ReflectionClass($class)->getFileName(), strlen(SentinelLib::getRoot()) + 1);
	}

	/**
	 * Les champs que nomment les corps publiés d'une ressource, toutes routes d'écriture confondues, par fichier.
	 *
	 * @return array<string, array<string, TRUE>>
	 */
	private static function getPublishedFields(array $spec): array {

		$published = [];

		foreach(new \ReflectionProperty('Api', 'routes')->getValue() as $requestMethod => $routes) {

			if($requestMethod === 'GET') {
				continue;
			}

			foreach($routes as $requestRoute => $route) {

				$operation = $spec['paths']['/'.$requestRoute][strtolower($requestMethod)] ?? NULL;

				if($operation === NULL) {
					continue;
				}

				$file = self::getFile($route['class']);

				$published[$file] ??= [];
				$published[$file] += self::getSchemaFields($operation['requestBody']['content']['application/json']['schema'] ?? [], $spec['components']['schemas']);

			}

		}

		return $published;

	}

	/**
	 * Les champs d'un corps, ceux de ses formes au choix compris : une modification se publie complète ou partielle.
	 *
	 * @return array<string, TRUE>
	 */
	private static function getSchemaFields(array $schema, array $schemas): array {

		if(isset($schema['$ref'])) {
			return self::getSchemaFields($schemas[substr($schema['$ref'], strlen('#/components/schemas/'))], $schemas);
		}

		$fields = array_fill_keys(array_keys((array)($schema['properties'] ?? [])), TRUE);

		foreach(['oneOf', 'anyOf', 'allOf'] as $kind) {
			foreach($schema[$kind] ?? [] as $part) {
				$fields += self::getSchemaFields($part, $schemas);
			}
		}

		return $fields;

	}

	/**
	 * Les codes dont une route déclare la raison (`precondition` de `apiRoutes()`, \ApiRoute::setReason()), par
	 * fichier de ressource : le refus sort alors sous cette raison, en français, et non sous son message. Seule la
	 * déclaration se lit ici, sans le source : un code déclaré par une route du fichier y vaut pour toutes, et
	 * ApiPreconditionSentinel tient la déclaration juste route par route.
	 *
	 * @return array<string, array<string, TRUE>>
	 */
	private static function getDeclaredReasons(): array {

		$declarations = ApiUi::getRoutes();

		\ApiRoute::getDeclaredRoutes(\api\ApiSetting::VERSIONS[count(\api\ApiSetting::VERSIONS) - 1]);

		$declared = [];

		foreach(new \ReflectionProperty('Api', 'routes')->getValue() as $requestMethod => $routes) {

			foreach($routes as $requestRoute => $route) {

				$precondition = $declarations[$requestMethod.' '.$requestRoute]['precondition'] ?? [];

				if(is_array($precondition) === FALSE or $precondition === []) {
					continue;
				}

				$file = self::getFile($route['class']);

				foreach(array_keys($precondition) as $code) {
					$declared[$file][$code] = TRUE;
				}

			}

		}

		return $declared;

	}

	/**
	 * Un code construit (`missing_*`) est déclaré par tout code déclaré qui commence comme lui.
	 */
	private static function isDeclared(string $code, array $declared): bool {

		if(str_ends_with($code, '*') === FALSE) {
			return isset($declared[$code]);
		}

		foreach(array_keys($declared) as $declaredCode) {

			if(str_starts_with($declaredCode, substr($code, 0, -1))) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Les codes des exceptions levées sans arguments, chacun avec la ligne de sa première levée : un
	 * même code levé deux fois dans un fichier y est un seul cas, qui a un seul message à traduire.
	 *
	 * @return array<string, int>
	 */
	private static function findRouteMessages(string $code): array {

		preg_match_all(self::ROUTE_MESSAGE_PATTERN, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

		$found = [];

		foreach($matches as $match) {

			// Un code concaténé se déclare par sa partie écrite : `missing_*`
			$key = $match[1][0].(($match[2][0] ?? '') === '' ? '' : '*');

			$found[$key] ??= substr_count($code, "\n", 0, $match[0][1]) + 1;

		}

		return $found;

	}

	/**
	 * Les champs que le source d'une ressource lit dans le corps, chacun avec la ligne de sa première lecture :
	 * `$data->body['x']`, `array_key_exists('x', $data->body)` et `getArgument($data, $data->body, '?x', …)`. Une
	 * affectation n'est pas une lecture, sauf `??=`, qui garde la valeur envoyée.
	 *
	 * @return array<string, int>
	 */
	private static function findBodyFields(string $code): array {

		$tokens = SentinelLib::getTokens($code);
		$found = [];

		foreach($tokens as $i => [$type, $text, $line]) {

			if($type !== T_STRING or $text !== 'body' or $tokens[$i - 1][0] !== T_OBJECT_OPERATOR) {
				continue;
			}

			if($tokens[$i + 1][0] === '[') {
				$field = ($tokens[$i + 3][0] === ']' and $tokens[$i + 4][0] !== '=') ? $tokens[$i + 2] : NULL;
			} else {

				// Le nom de la fonction est six jetons avant `body` dans les deux appels
				$field = match($tokens[$i - 6][1] ?? NULL) {
					'array_key_exists' => $tokens[$i - 4],
					'getArgument' => $tokens[$i + 2],
					default => NULL
				};

			}

			if(($field[0] ?? NULL) === T_CONSTANT_ENCAPSED_STRING) {
				$found[ltrim(self::getString($field), '?')] ??= $line;
			}

		}

		return $found;

	}

	/** @return string[] `Schéma.champ` */
	private static function findWriteShapes(array $spec): array {

		$found = [];

		foreach($spec['components']['schemas'] as $name => $schema) {

			if(str_ends_with($name, 'Write') === FALSE and str_ends_with($name, 'Update') === FALSE) {
				continue;
			}

			foreach($schema['properties'] ?? [] as $property => $propertySchema) {

				$type = $propertySchema['type'] ?? NULL;

				// Le générateur écrit `new \stdClass()` pour un élément dont il ne sait rien (`ApiDocLib::buildOpenApiSpec()`)
				if(
					($type === NULL and array_intersect_key($propertySchema, array_flip(['$ref', 'allOf', 'anyOf', 'oneOf', 'enum'])) === []) or
					($type === 'object' and isset($propertySchema['properties']) === FALSE and isset($propertySchema['additionalProperties']) === FALSE) or
					($type === 'array' and (array)($propertySchema['items'] ?? []) === [])
				) {
					$found[] = $name.'.'.$property;
				}

			}

		}

		sort($found);

		return $found;

	}

	/**
	 * Les niveaux de listes et d'objets de l'envoi le plus profond de chaque route. Un champ s'envoie aussi sous
	 * `expected`, tel que la réponse le rend, donc sous deux objets ; un autre élément que la réponse porte n'y passe pas
	 * (`ModuleApi::getExpectedSnapshot()`).
	 *
	 * @return array<string, int>
	 */
	private static function getBodyLevels(array $spec): array {

		$schemas = $spec['components']['schemas'];
		$levels = [];

		foreach($spec['paths'] as $path => $operations) {

			foreach($operations as $method => $operation) {

				$schema = $operation['requestBody']['content']['application/json']['schema'] ?? NULL;

				if($schema === NULL) {
					continue;
				}

				$number = self::getLevels($schema, $schemas);

				if(isset($schema['properties']['expected'])) {

					$name = basename($operation['responses'][200]['content']['application/json']['schema']['$ref']);

					foreach($schemas[$name]['properties'] as $property) {
						$number = max($number, 2 + self::getLevels($property, $schemas, elements: FALSE));
					}

				}

				$levels[strtoupper($method).' '.$path] = $number;

			}

		}

		return $levels;

	}

	/**
	 * @param bool $elements Suivre les schémas nommés, ceux des autres éléments.
	 * @param string[] $seen Ceux déjà suivis : un schéma qui se contient lui-même compte une fois.
	 */
	private static function getLevels(array $schema, array $schemas, bool $elements = TRUE, array $seen = []): int {

		if(isset($schema['$ref'])) {

			$name = basename($schema['$ref']);

			if($elements === FALSE or in_array($name, $seen, TRUE)) {
				return 0;
			}

			return self::getLevels($schemas[$name], $schemas, $elements, [...$seen, $name]);

		}

		$getMax = fn(array $parts): int => max([0, ...array_map(
			fn(array $part): int => self::getLevels($part, $schemas, $elements, $seen),
			$parts
		)]);

		$variants = $getMax([...($schema['allOf'] ?? []), ...($schema['oneOf'] ?? []), ...($schema['anyOf'] ?? [])]);

		if(array_intersect((array)($schema['type'] ?? []), ['array', 'object']) === []) {
			return $variants;
		}

		$parts = [...array_values($schema['properties'] ?? []), $schema['items'] ?? NULL, $schema['additionalProperties'] ?? NULL];

		return max($variants, 1 + $getMax(array_filter($parts, is_array(...))));

	}

	public function testRouteMessage(): void {

		$this->assertDeclared('routeMessage', self::ROUTE_MESSAGE, 'refus d\'une route sans arguments, dont le message sort en anglais par l\'API. Lever le refus de build() qui existe déjà pour le même cas, ou l\'exception avec ses arguments et son entrée Api::<code> dans framework/api/ui/Alert.u.php, ou, pour une 412, déclarer sa raison dans la clé precondition de la route, dans apiRoutes() du ui/Dev.o.php de son package');

	}

	public function testWriteShape(): void {

		$found = self::findWriteShapes($this->spec);

		$new = array_diff($found, array_keys(self::WRITE_SHAPE));
		$stale = array_diff(array_keys(self::WRITE_SHAPE), $found);

		$this->assertEquals([], array_values($new), 'champ d\'écriture sans forme documentée, à décrire par son type, ses properties ou ses items dans apiFields() de ui/Dev.o.php : '.implode(', ', $new));
		$this->assertEquals([], array_values($stale), 'champ maintenant décrit, à retirer de WRITE_SHAPE : '.implode(', ', $stale));

	}

	public function testBodyField(): void {

		$this->assertDeclared('bodyField', self::BODY_FIELD, 'champ du corps qu\'une route lit sans qu\'aucun corps publié de sa ressource le nomme. Le décrire dans apiFields() du ui/Dev.o.php de son package, ou dans le body de la route, dans apiRoutes()');

	}

	public function testBodyDepth(): void {

		$levels = self::getBodyLevels($this->spec);

		$this->assertTrue($levels !== [], 'témoin : la référence publie des corps');

		$isExpected = fn(array $operation): bool => isset($operation['requestBody']['content']['application/json']['schema']['properties']['expected']);

		$this->assertTrue(array_any($this->spec['paths'], fn(array $operations): bool => array_any($operations, $isExpected)), 'témoin : `expected` se publie en propre dans le corps, où getBodyLevels() le compte');

		$max = \ApiRoute::BODY_DEPTH - 1;
		$tooDeep = array_filter($levels, fn(int $number): bool => $number > $max);

		$this->assertEquals([], $tooDeep, 'corps publié de plus de '.$max.' niveaux, que le socle refuse : aplatir le champ, ou relever \ApiRoute::BODY_DEPTH');

	}

	public function testDetectorFindsTheRouteMessage(): void {

		$code = <<<'CODE'
		<?php
		throw new \ApiException('Missing customer', 'missing_customer', 400);
		throw new \ApiException('Not found', 'not_found', 404, []);
		throw new \ResourceApiException($fw);
		throw new \ApiException(
			'Unknown plant',
			'unknown_plant'
		);
		throw new \ApiException('Missing customer again', 'missing_customer', 400);
		throw new \ApiException('Missing '.$property, 'missing_'.$property, 400);
		throw new \ApiException('Unknown item '.var_export($id, TRUE), 'unknown_item', 404);
		throw new \ApiException('There are already '.$cFinancialYear->count().' years open', 'max_open', 412);
		throw new \ApiException('Can not '.$action, 'accept_'.strtolower($action), 412);
		throw new \ApiException('Missing plantsList', 'missing_plantsList', 400);
		throw new \ApiException('Can not '.$action, 'accept_'.$action, 412, []);
		CODE;

		$this->assertEquals([
			'missing_customer' => 2,
			'unknown_plant' => 5,
			'missing_*' => 10,
			'unknown_item' => 11,
			'max_open' => 12,
			'accept_*' => 13,
			'missing_plantsList' => 14,
		], self::findRouteMessages($code));

	}

	public function testDetectorFindsTheWriteShape(): void {

		$spec = ['components' => ['schemas' => [
			'TaskWrite' => ['properties' => [
				'fertilizer' => ['type' => 'object'],
				'treatment' => ['type' => 'object', 'properties' => ['dose' => ['type' => 'number']]],
				'methods' => ['type' => 'array', 'items' => ['type' => 'integer']],
				'catalogs' => ['type' => 'array'],
			]],
			'Task' => ['properties' => ['fertilizer' => ['type' => 'object']]],
		]]];

		$this->assertEquals(['TaskWrite.catalogs', 'TaskWrite.fertilizer'], self::findWriteShapes($spec));

	}

	public function testDetectorFindsTheBodyField(): void {

		$code = <<<'CODE'
		<?php
		// $data->body['commented'] n'est pas lu
		if(array_key_exists('sale', $data->body) === FALSE) {
			throw new \ApiException('Missing sale', 'missing_sale', 400);
		}
		$sale = $data->body['sale'];
		$mode = $data->body['mode'] ?? NULL;
		$this->getArgument($data, $data->body, '?parent', new \FilterValidator('serial'));
		$data->body['paid'] ??= NULL;
		if($data->body['compared'] === NULL) {
			$data->body['written'] = 1;
		}
		$count = count($data->body['tasks'][0]);
		$value = $data->body[$property];
		$data->e->build(['built'], $data->body, new \PropertyList('create', 'api'));
		$name = $data->e['element'];
		array_key_exists('input', $input);
		CODE;

		$this->assertEquals([
			'sale' => 3,
			'mode' => 7,
			'parent' => 8,
			'paid' => 9,
			'compared' => 10,
			'tasks' => 13,
		], self::findBodyFields($code));

	}

	public function testDetectorReadsThePublishedBody(): void {

		$schemas = [
			'SaleUpdate' => ['properties' => ['customer' => ['type' => 'integer']]],
			'SaleFree' => ['type' => 'object', 'additionalProperties' => TRUE],
		];

		$this->assertEquals([
			'expected' => TRUE,
			'customer' => TRUE,
			'properties' => TRUE,
		], self::getSchemaFields([
			'properties' => ['expected' => ['type' => 'object', 'properties' => ['nested' => []]]],
			'oneOf' => [['$ref' => '#/components/schemas/SaleUpdate'], ['properties' => ['properties' => ['type' => 'array']]]]
		], $schemas));

		$this->assertEquals([], self::getSchemaFields(['$ref' => '#/components/schemas/SaleFree'], $schemas), 'un objet libre ne nomme aucun champ');

	}

	public function testDetectorCountsTheLevels(): void {

		$spec = [
			'components' => ['schemas' => [
				'Series' => ['type' => 'object', 'properties' => [
					'name' => ['type' => 'string'],
					'cultivations' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Cultivation']],
					'coordinates' => ['type' => ['array', 'null'], 'items' => ['type' => 'array', 'items' => ['type' => 'number']]],
				]],
				'Cultivation' => ['type' => 'object', 'properties' => [
					'harvest' => ['type' => 'object', 'additionalProperties' => ['type' => 'number']],
					'series' => ['$ref' => '#/components/schemas/Series'],
				]],
				'SeriesWrite' => ['type' => 'object', 'properties' => [
					'cultivations' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Cultivation']],
				]],
			]],
		];

		$getRoute = fn(array $schema): array => [
			'requestBody' => ['content' => ['application/json' => ['schema' => $schema]]],
			'responses' => [200 => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Series']]]]],
		];

		$spec['paths'] = [
			'/name' => ['get' => ['responses' => []], 'post' => $getRoute(['type' => 'object', 'properties' => ['name' => ['type' => 'string']]])],
			'/series' => ['post' => $getRoute(['$ref' => '#/components/schemas/SeriesWrite'])],
			'/series/{id}' => ['put' => $getRoute([
				'type' => 'object',
				'properties' => ['expected' => ['type' => 'object', 'additionalProperties' => TRUE]],
				'oneOf' => [['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]]
			])],
		];

		$this->assertEquals([
			'POST /name' => 1,
			// Le corps, la liste, la culture, sa série, puis les deux listes des coordonnées
			'POST /series' => 6,
			// Le corps, `expected`, puis les deux listes des coordonnées : les cultures sont d'autres éléments
			'PUT /series/{id}' => 4,
		], self::getBodyLevels($spec));

	}

}
?>
