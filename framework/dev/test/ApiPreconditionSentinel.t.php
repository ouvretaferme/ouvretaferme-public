<?php
namespace dev;

/**
 * Les refus en 412 de l'API et la raison que chaque route en déclare.
 *
 * **De quoi c'est l'inventaire.** La raison d'une 412 se déclare par la route, une fois, dans la clé
 * `precondition` de son entrée dans `apiRoutes()` du `ui/Dev.o.php` de son package : une liste
 * `code => raison`, que le refus rend à la place de son message (`ApiRoute::setReason()`) et que la
 * documentation publie (`ApiDocLib::getPreconditionResponse()`). Une liste vide dit qu'aucune condition
 * métier ne refuse la route, et retire sa 412 de la documentation. Trois règles, relevées sur les routes
 * des modules documentés :
 *
 * - `undeclared` : un code 412 que la route lève sans que sa raison soit déclarée. Le refus sort alors
 *   sous le message de sa levée, souvent en anglais, et la documentation sous une phrase générique.
 * - `unraised` : une route qui publie la 412 générique sans en lever aucune. Elle se déclare vide.
 * - `constructed` : un code déclaré que la route ne lève pas, faute de quoi la documentation publie
 *   un refus qui n'arrive jamais. Un code construit par concaténation (`'accept_'.$action`) ne se lit
 *   pas dans le source, et se déclare ici pour la route qui le lève.
 *
 * Le source fait foi : un cas relevé se corrige dans la déclaration de la route, et la liste ne fait
 * que baisser. Elle se déclare par cas, `<fichier de la ressource>:<MÉTHODE route>[:<code>]`.
 *
 * **Le lecteur.** Il part du callback de la route et du `load()` de sa ressource, que le socle joue pour
 * toute route (`ApiRoute::loadInput()`), et suit les méthodes que chacun appelle sur sa classe
 * (`$this->`, `self::`, `static::`, `parent::`), les méthodes statiques d'une autre ressource
 * (`Course_0_1betaApi::updateOrder()`), et les closures que le callback capture, comme le `$build`
 * passé à `create()` ou `update()`. Il relève chaque `new \ApiException()` dont le statut est 412
 * écrit en chiffres. Il compte large : un `load()` qui ne lève que sous une méthode compte pour toutes
 * les routes de sa ressource. Il ne suit ni un Lib ni un module, qui ne lèvent pas d'`ApiException`.
 * L'`accept*` jugé par le socle à la création, à la modification et à la suppression ne compte que si
 * le module peut refuser (`ApiDocLib::acceptsOverridden()`).
 *
 * Lancement : dev/test package=dev file=ApiPreconditionSentinel
 */
class ApiPreconditionSentinelTest extends SentinelTest {

	const UNDECLARED = [
		'accounting/invoicing/api/Invoicing_0_1beta.a.php:GET invoicingList:accept_pdp' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'base/hr/api/Absence_0_1beta.a.php:DELETE absence/{id}:accept_delete' => 'garde jamais levée : Absence_0_1betaApi::load() refuse en 400 sans RH, et acceptDelete() retombe sur acceptRead(), la RH allumée ; [] déclaré',
		'base/hr/api/Absence_0_1beta.a.php:POST absence:accept_create' => 'garde jamais levée : Absence_0_1betaApi::load() refuse en 400 sans RH, et acceptCreate() retombe sur acceptRead(), la RH allumée ; [] déclaré',
		'base/hr/api/Absence_0_1beta.a.php:PUT absence/{id}:accept_update' => 'garde jamais levée : Absence_0_1betaApi::load() refuse en 400 sans RH, et acceptUpdate() retombe sur acceptRead(), la RH allumée ; [] déclaré',
		'base/hr/api/Presence_0_1beta.a.php:DELETE presence/{id}:hr_closed' => 'garde jamais levée, sans phrase : l\'API d\'un producteur ou d\'une boutique demande la même offre que la RH (ApiData::authorized(), acceptFeature(FEATURE_API)), et un groupe n\'a aucune période de présence (Teammate::acceptCreate() exige un producteur)',
		'base/structure/api/Invite_0_1beta.a.php:POST invite:accept_create' => 'garde jamais levée : une structure fermée ferme l\'accès de son équipe, et ApiData::authorized() refuse la clé en 403 (MemberLib::isAdmin()), et une AMAP n\'a pas l\'API (Structure::acceptApi()) ; [] déclaré',
		'base/structure/api/Member_0_1beta.a.php:GET member/{id}:admin_not_writable' => 'garde jamais levée : Member_0_1betaApi::load() ne lève que sous PUT et DELETE ; [] déclaré',
		'base/structure/api/Member_0_1beta.a.php:GET member/{id}:ghost_not_writable' => 'garde jamais levée : Member_0_1betaApi::load() ne lève que sous PUT et DELETE ; [] déclaré',
		'base/structure/api/Member_0_1beta.a.php:GET member/{id}:no_access_not_writable' => 'garde jamais levée : Member_0_1betaApi::load() ne lève que sous PUT et DELETE ; [] déclaré',
		'base/structure/api/Member_0_1beta.a.php:GET memberList:admin_not_writable' => 'garde jamais levée : Member_0_1betaApi::load() ne lève que sous PUT et DELETE ; [] déclaré',
		'base/structure/api/Member_0_1beta.a.php:GET memberList:ghost_not_writable' => 'garde jamais levée : Member_0_1betaApi::load() ne lève que sous PUT et DELETE ; [] déclaré',
		'base/structure/api/Member_0_1beta.a.php:GET memberList:no_access_not_writable' => 'garde jamais levée : Member_0_1betaApi::load() ne lève que sous PUT et DELETE ; [] déclaré',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:DELETE invoice/{id}:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:DELETE invoice/{id}:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:DELETE invoice/{id}:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:DELETE invoice/{id}:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}/download:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}/download:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}/download:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}/download:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoice/{id}:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoiceList:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoiceList:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoiceList:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:GET invoiceList:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/cancel:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/cancel:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/cancel:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/cancel:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/confirm:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/confirm:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/confirm:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/confirm:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/neverPaid:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/neverPaid:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/neverPaid:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/neverPaid:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/payments:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/payments:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/payments:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/payments:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/regenerate:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/regenerate:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/regenerate:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/regenerate:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/remind:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/remind:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/remind:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/remind:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/send:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/send:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/send:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PATCH invoice/{id}/send:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:POST invoice/deposit:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:POST invoice:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:POST invoice:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PUT invoice/{id}:accept_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PUT invoice/{id}:accept_generate_deposit' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PUT invoice/{id}:accept_invoice' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/selling/api/Invoice_0_1beta.a.php:PUT invoice/{id}:structure_not_legal' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Date_0_1beta.a.php:GET shopDate/{id}/itemsList:source_not_allowed' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Date_0_1beta.a.php:GET shopDate/{id}/salesList:source_not_allowed' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Date_0_1beta.a.php:GET shopDate/{id}:source_not_allowed' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Date_0_1beta.a.php:GET shopDateList:source_not_allowed' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Date_0_1beta.a.php:POST shopDate:accept_create' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Date_0_1beta.a.php:PUT shopDate/{id}:source_not_allowed' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Department_0_1beta.a.php:DELETE shopDepartment/{id}:accept_delete' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Department_0_1beta.a.php:PUT shopDepartment/{id}:accept_update' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'commercialisation/shop/api/Shop_0_1beta.a.php:PUT shop/{id}:accept_update' => 'raison à déclarer dans la clé precondition de la route, lot R-refus-412',
		'main/learning/api/Chapter_0_1beta.a.php:POST chapter:accept_create' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Chapter_0_1beta.a.php:PUT chapter/{id}:accept_update' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Course_0_1beta.a.php:POST course:accept_create' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Course_0_1beta.a.php:PUT course/{id}:accept_update' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Faq_0_1beta.a.php:DELETE faq/{id}:accept_delete' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Faq_0_1beta.a.php:POST faq:accept_create' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Faq_0_1beta.a.php:PUT faq/{id}:accept_update' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Lesson_0_1beta.a.php:POST lesson:accept_create' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Lesson_0_1beta.a.php:PUT lesson/{id}:accept_update' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Phase_0_1beta.a.php:DELETE phase/{id}:accept_delete' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Phase_0_1beta.a.php:POST phase:accept_create' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Phase_0_1beta.a.php:PUT phase/{id}:accept_update' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
		'main/learning/api/Question_0_1beta.a.php:DELETE question/{id}:accept_delete' => 'garde jamais levée : validateStructure() refuse avant elle toute structure où Course::acceptWrite() dirait non ; [] déclaré',
	];

	const UNRAISED = [
	];

	const CONSTRUCTED = [
		'accounting/financialYear/api/FinancialYear_0_1beta.a.php:GET financialYear/{id}/balance:no_balance' => 'levé par \'no_\'.$document dans assertDoubleEntry(), où $document vaut balance',
		'accounting/financialYear/api/FinancialYear_0_1beta.a.php:GET financialYear/{id}/book:no_book' => 'levé par \'no_\'.$document dans assertDoubleEntry(), où $document vaut book',
		'base/product/api/Product_0_1beta.a.php:PATCH product/{id}/disableStock:accept_disablestock' => 'levé par \'accept_\'.strtolower($action), où $action vaut disableStock',
		'base/product/api/Product_0_1beta.a.php:PATCH product/{id}/enableStock:accept_enablestock' => 'levé par \'accept_\'.strtolower($action), où $action vaut enableStock',
	];

	/**
	 * Les 412 du socle, levées par `ModuleApi` sur l'`accept*` du geste quand il rend faux.
	 */
	const SOCLE = [
		'accept_create' => 'acceptCreate',
		'accept_update' => 'acceptUpdate',
		'accept_delete' => 'acceptDelete',
	];

	const SOCLE_FILE = 'framework/core/Api.php';

	/** @var array<string, array> */
	private array $tokens = [];

	/** @var array<string, array<array{string, string, int}>> */
	private array $read = [];

	/** @var string[] */
	private array $unknown = [];

	/**
	 * La ligne que nomme chaque cas relevé, dans le fichier qui ouvre sa clé.
	 *
	 * @var array<string, int>
	 */
	private array $located = [];

	public function init() {

		$libModule = new ModuleLib();
		$libModule->load();

		$modules = ApiDocLib::getDocumentedModules();
		$spec = ApiDocLib::buildOpenApiSpec($modules, $libModule);

		$declarations = ApiUi::getRoutes();
		$version = str_replace('.', '_', \api\ApiSetting::VERSIONS[count(\api\ApiSetting::VERSIONS) - 1]);

		$documented = [];

		foreach($modules as $module) {
			$documented[$module.'_'.$version.'Api'] = $module;
		}

		$registered = [];

		foreach(new \ReflectionProperty('Api', 'routes')->getValue() as $requestMethod => $routes) {

			foreach($routes as $requestRoute => $route) {

				$key = $requestMethod.' '.$requestRoute;
				$registered[$key] = TRUE;

				if(isset($documented[$route['class']]) === FALSE) {
					continue;
				}

				$file = $this->getRelative(new \ReflectionClass($route['class'])->getFileName());
				$line = new \ReflectionFunction($route['callback'])->getStartLine();

				$declaration = $declarations[$key] ?? [];
				$preconditions = (is_array($declaration) and array_key_exists('precondition', $declaration)) ? $declaration['precondition'] : NULL;

				$raised = $this->getRaised($route, $documented[$route['class']]);

				foreach($raised as $code => [$raisedIn, $raisedAt]) {

					// La clé se range sous la ressource, qui déclare la raison : une levée hors de son fichier, celle du
					// socle par exemple, se situe à la ligne où la ressource pose la route, seule à mener quelque part
					if(self::isDeclared($code, $preconditions ?? []) === FALSE) {

						$located = ($raisedIn === $file) ? $raisedAt : $this->getRouteLine($file, $route);

						$this->addFoundKey('undeclared', $file, $key.':'.$code, $located);
						$this->located[$file.':'.$key.':'.$code] = $located;

					}

				}

				foreach(array_keys($preconditions ?? []) as $code) {

					if(array_key_exists($code, $raised) === FALSE) {
						$this->addFoundKey('constructed', $file, $key.':'.$code, $line);
					}

				}

				if(
					$preconditions === NULL and
					$raised === [] and
					isset($spec['paths']['/'.$requestRoute][strtolower($requestMethod)]['responses']['412'])
				) {
					$this->addFoundKey('unraised', $file, $key, $line);
				}

			}

		}

		foreach($declarations as $key => $declaration) {

			if(
				is_array($declaration) and
				array_key_exists('precondition', $declaration) and
				isset($registered[$key]) === FALSE
			) {
				$this->unknown[] = $key;
			}

		}

	}

	public function testUndeclared(): void {

		$this->assertDeclared('undeclared', self::UNDECLARED, 'code 412 levé par une route sans raison déclarée : déclarer sa raison dans la clé precondition de la route, dans apiRoutes() du ui/Dev.o.php de son package');

	}

	public function testUnraised(): void {

		$this->assertDeclared('unraised', self::UNRAISED, 'route qui publie la 412 générique sans en lever aucune : déclarer \'precondition\' => [] pour la route, dans apiRoutes() du ui/Dev.o.php de son package');

	}

	public function testConstructed(): void {

		$this->assertDeclared('constructed', self::CONSTRUCTED, 'code déclaré dans la clé precondition que la route ne lève pas : retirer le code de la déclaration, ou, s\'il se construit par concaténation, le déclarer dans CONSTRUCTED');

	}

	/**
	 * Un cas se range sous le fichier de sa ressource, et la ligne qu'il nomme est dans ce fichier : celle du
	 * socle, dans `framework/core/Api.php`, ne mènerait nulle part.
	 */
	public function testEveryCaseLeadsIntoItsFile(): void {

		$outside = [];

		foreach($this->located as $key => $line) {

			$path = strtok($key, ':');

			if($line < 1 or $line > count(file(SentinelLib::getRoot().'/'.$path))) {
				$outside[] = $key.' (ligne '.$line.')';
			}

		}

		$this->assertEquals([], $outside, 'cas relevé sous une ligne hors du fichier de sa ressource, à corriger dans le lecteur de la sentinelle : '.implode(', ', $outside));

	}

	public function testDeclaredRoutesExist(): void {

		$this->assertEquals([], $this->unknown, 'clé precondition déclarée pour une route qu\'aucune ressource ne pose, à corriger dans apiRoutes() du ui/Dev.o.php : '.implode(', ', $this->unknown));

	}

	/**
	 * La ligne où la ressource pose une route : l'appel dont le premier argument est le motif écrit de la route,
	 * celui de la méthode qui l'a posée (`declaredBy`) de préférence, ou la ligne de la classe pour une route
	 * qu'elle hérite.
	 */
	private function getRouteLine(string $file, array $route): int {

		$tokens = $this->readTokens($file);
		$literal = "'".$route['requestRoute']."'";

		$found = NULL;

		foreach($tokens as $position => [$type, $text, $line]) {

			if(
				$type !== T_CONSTANT_ENCAPSED_STRING or
				$text !== $literal or
				($tokens[$position - 1][0] ?? NULL) !== '(' or
				($tokens[$position - 2][0] ?? NULL) !== T_STRING
			) {
				continue;
			}

			if($tokens[$position - 2][1] === $route['declaredBy']) {
				return $line;
			}

			$found ??= $line;

		}

		return $found ?? new \ReflectionClass($route['class'])->getStartLine();

	}

	/**
	 * Un code construit (`accept_*`) est déclaré par tout code déclaré qui commence comme lui.
	 */
	private static function isDeclared(string $code, array $preconditions): bool {

		if(str_ends_with($code, '*') === FALSE) {
			return array_key_exists($code, $preconditions);
		}

		$prefix = substr($code, 0, -1);

		foreach(array_keys($preconditions) as $declared) {

			if(str_starts_with($declared, $prefix)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Les codes 412 qu'une route lève, chacun avec le fichier et la ligne de sa première levée.
	 *
	 * @return array<string, array{string, int}>
	 */
	private function getRaised(array $route, string $module): array {

		$raises = array_merge(
			$this->read(new \ReflectionFunction($route['callback']), $route['class']),
			$this->read(new \ReflectionMethod($route['class'], 'load'), $route['class'])
		);

		$raised = [];

		foreach($raises as [$code, $file, $line]) {

			if(
				$file === self::SOCLE_FILE and
				isset(self::SOCLE[$code]) and
				ApiDocLib::acceptsOverridden($module, self::SOCLE[$code]) === FALSE
			) {
				continue;
			}

			$raised[$code] ??= [$file, $line];

		}

		ksort($raised);

		return $raised;

	}

	/**
	 * Les levées 412 d'une fonction et de ce qu'elle appelle, `$class` étant la classe sur laquelle se
	 * résolvent `$this->` et `static::`.
	 *
	 * @return array<array{string, string, int}> code, fichier, ligne
	 */
	private function read(\ReflectionFunctionAbstract $function, string $class): array {

		$file = $this->getRelative($function->getFileName());
		$tokens = $this->readTokens($file);
		[$from, $to] = self::getBody($tokens, $function);

		$key = $class.'|'.$file.':'.$from;

		if(isset($this->read[$key])) {
			return $this->read[$key];
		}

		// Une fonction qui s'appelle elle-même, de près ou de loin, ne se relit pas
		$this->read[$key] = [];

		$raises = [];

		foreach(self::findRaises($tokens, $from, $to) as [$code, $line]) {
			$raises[] = [$code, $file, $line];
		}

		$declaring = ($function instanceof \ReflectionMethod) ? $function->getDeclaringClass()->getName() : ($function->getClosureScopeClass()?->getName() ?? $class);
		$namespace = SentinelLib::getNamespace($tokens);

		foreach(self::findCalls($tokens, $from, $to) as [$target, $method]) {

			[$owner, $late] = match($target) {
				'$this', 'static' => [$class, $class],
				'self' => [$declaring, $class],
				'parent' => [get_parent_class($declaring) ?: NULL, $class],
				default => self::resolveResource($target, $namespace),
			};

			if($owner === NULL or method_exists($owner, $method) === FALSE) {
				continue;
			}

			array_push($raises, ...$this->read(new \ReflectionMethod($owner, $method), $late));

		}

		if($function instanceof \ReflectionFunction) {

			foreach($function->getClosureUsedVariables() as $variable) {

				if($variable instanceof \Closure) {
					array_push($raises, ...$this->read(new \ReflectionFunction($variable), $class));
				}

			}

		}

		return $this->read[$key] = $raises;

	}

	/**
	 * La ressource que nomme un appel statique, et la classe sur laquelle il se résout : seule une autre
	 * classe d'API se suit.
	 *
	 * @return array{?string, ?string}
	 */
	private static function resolveResource(string $name, string $namespace): array {

		$class = str_starts_with($name, '\\') ? substr($name, 1) : ltrim($namespace.'\\'.$name, '\\');

		if(class_exists($class) === FALSE or is_subclass_of($class, 'Api') === FALSE) {
			return [NULL, NULL];
		}

		return [$class, $class];

	}

	/**
	 * La première et la dernière position du corps d'une fonction parmi les jetons de son fichier.
	 *
	 * Une méthode se trouve par son nom. Une closure se trouve sur sa première ligne : une closure
	 * `function` est celle dont le corps finit sur sa dernière ligne, une closure `fn` est la première
	 * de la ligne, et son corps va jusqu'à la virgule, au point-virgule ou à la parenthèse qui la ferme.
	 *
	 * @return array{int, int}
	 */
	private static function getBody(array $tokens, \ReflectionFunctionAbstract $function): array {

		foreach($tokens as $position => [$type, , $line]) {

			if(
				$line < $function->getStartLine() or
				$line > $function->getEndLine()
			) {
				continue;
			}

			if($function instanceof \ReflectionMethod) {

				if($type !== T_FUNCTION or self::getFunctionName($tokens, self::getOpening($tokens, $position)) !== $function->getName()) {
					continue;
				}

				$opening = self::getOpening($tokens, $position);

				return [$opening, SentinelLib::getClosing($tokens, $opening)];

			}

			if($line !== $function->getStartLine()) {
				continue;
			}

			if($type === T_FN) {
				return [$position, self::getArrowEnd($tokens, $position)];
			}

			if($type === T_FUNCTION) {

				$opening = self::getOpening($tokens, $position);
				$closing = SentinelLib::getClosing($tokens, $opening);

				if($tokens[$closing][2] === $function->getEndLine()) {
					return [$opening, $closing];
				}

			}

		}

		throw new \Exception('Body of '.$function->getName().' not found in '.$function->getFileName().':'.$function->getStartLine());

	}

	/**
	 * L'accolade qui ouvre le corps de la fonction dont le mot `function` est en `$position`.
	 */
	private static function getOpening(array $tokens, int $position): int {

		for($i = $position; isset($tokens[$i]); $i++) {

			if($tokens[$i][0] === '{') {
				return $i;
			}

			// Une méthode abstraite n'a pas de corps
			if($tokens[$i][0] === ';') {
				return $i;
			}

		}

		return $position;

	}

	/**
	 * La fin d'une closure `fn` : le dernier jeton de son expression, avant la virgule, le point-virgule
	 * ou la parenthèse qui la ferme.
	 */
	private static function getArrowEnd(array $tokens, int $position): int {

		$depth = 0;

		for($i = $position + 1; isset($tokens[$i]); $i++) {

			$type = $tokens[$i][0];

			if(in_array($type, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], TRUE)) {
				$depth++;
			} else if(in_array($type, [')', ']', '}'], TRUE)) {

				if($depth === 0) {
					return $i - 1;
				}

				$depth--;

			} else if(($type === ',' or $type === ';') and $depth === 0) {
				return $i - 1;
			}

		}

		return count($tokens) - 1;

	}

	/**
	 * Les levées 412 entre deux positions : chaque `new \ApiException()` dont le troisième argument est 412,
	 * avec son code et sa ligne. Un code écrit en un seul texte se lit tel quel ; un code construit se lit par
	 * sa partie écrite suivie de `*` (`accept_*`), ou `*` seul quand rien n'en est écrit.
	 *
	 * @return array<array{string, int}>
	 */
	private static function findRaises(array $tokens, int $from, int $to): array {

		$raises = [];

		for($i = $from; $i <= $to; $i++) {

			if(
				$tokens[$i][0] !== T_NEW or
				in_array($tokens[$i + 1][1] ?? NULL, ['ApiException', '\\ApiException'], TRUE) === FALSE or
				($tokens[$i + 2][0] ?? NULL) !== '('
			) {
				continue;
			}

			$arguments = self::getArguments($tokens, $i + 2);

			if(
				count($arguments) < 3 or
				count($arguments[2]) !== 1 or
				$arguments[2][0][1] !== '412'
			) {
				continue;
			}

			$code = $arguments[1];

			$written = ($code[0][0] === T_CONSTANT_ENCAPSED_STRING) ? substr($code[0][1], 1, -1) : '';

			$raises[] = [(count($code) === 1 and $written !== '') ? $written : $written.'*', $tokens[$i][2]];

		}

		return $raises;

	}

	/**
	 * Les jetons de chaque argument de l'appel dont la parenthèse ouvrante est en `$opening`.
	 *
	 * @return array<array<array{int|string, string, int}>>
	 */
	private static function getArguments(array $tokens, int $opening): array {

		$closing = SentinelLib::getClosing($tokens, $opening);

		$arguments = [[]];
		$depth = 0;

		for($i = $opening + 1; $i < $closing; $i++) {

			$type = $tokens[$i][0];

			if(in_array($type, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], TRUE)) {
				$depth++;
			} else if(in_array($type, [')', ']', '}'], TRUE)) {
				$depth--;
			} else if($type === ',' and $depth === 0) {
				$arguments[] = [];
				continue;
			}

			$arguments[array_key_last($arguments)][] = $tokens[$i];

		}

		return $arguments;

	}

	/**
	 * Les appels de méthode entre deux positions que le lecteur suit : sur `$this`, `self`, `static` et
	 * `parent`, et l'appel statique d'une classe nommée, chacun par sa cible et sa méthode.
	 *
	 * @return array<array{string, string}>
	 */
	private static function findCalls(array $tokens, int $from, int $to): array {

		$calls = [];

		for($i = $from; $i <= $to; $i++) {

			[$type, $text] = $tokens[$i];

			$operator = $tokens[$i + 1][0] ?? NULL;

			if(
				($tokens[$i + 2][0] ?? NULL) !== T_STRING or
				($tokens[$i + 3][0] ?? NULL) !== '('
			) {
				continue;
			}

			if($type === T_VARIABLE and $text === '$this' and ($operator === T_OBJECT_OPERATOR or $operator === T_NULLSAFE_OBJECT_OPERATOR)) {
				$calls[] = ['$this', $tokens[$i + 2][1]];
			} else if($operator === T_DOUBLE_COLON and ($type === T_STATIC or in_array($type, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], TRUE))) {
				$calls[] = [$text, $tokens[$i + 2][1]];
			}

		}

		return $calls;

	}

	private function readTokens(string $file): array {
		return $this->tokens[$file] ??= SentinelLib::getTokens(file_get_contents(SentinelLib::getRoot().'/'.$file));
	}

	private function getRelative(string $path): string {
		return str_starts_with($path, SentinelLib::getRoot().'/') ? substr($path, strlen(SentinelLib::getRoot()) + 1) : $path;
	}

	public function testReaderFindsTheRaises(): void {

		$code = <<<'CODE'
		<?php
		throw new \ApiException('Can not confirm', 'accept_status_confirmed', 412);
		throw new \ApiException('Missing customer', 'missing_customer', 400);
		throw new \ApiException('Can not '.$action, 'accept_'.strtolower($action), 412);
		throw new \ApiException(
			'Can not update',
			'accept_update',
			412,
			[]
		);
		$e = new \ApiException('There are already '.$c->count().' years open', 'max_open', 412);
		throw new \ApiException($message, $code, 412);
		throw new \ApiException('Can not create', 'accept_create', $status);
		throw new \ResourceApiException($fw);
		throw new ApiException('No document', 'no_document', 412, []);
		CODE;

		$tokens = SentinelLib::getTokens($code);

		$this->assertEquals([
			['accept_status_confirmed', 2],
			['accept_*', 4],
			['accept_update', 5],
			['max_open', 11],
			['*', 12],
			['no_document', 15],
		], self::findRaises($tokens, 0, count($tokens) - 1));

	}

	public function testReaderFindsTheCalls(): void {

		$code = <<<'CODE'
		<?php
		$this->getSale($data);
		$this?->getItem($data);
		self::check($data);
		static::validate($data);
		parent::load($data, $routeInfo);
		Course_0_1betaApi::updateOrder($data, 'chapter');
		\learning\Course_0_1betaApi::updateOrder($data, 'lesson');
		$data->api->load($data);
		$this->property;
		\selling\SaleLib::confirm($eSale);
		CODE;

		$tokens = SentinelLib::getTokens($code);

		$this->assertEquals([
			['$this', 'getSale'],
			['$this', 'getItem'],
			['self', 'check'],
			['static', 'validate'],
			['parent', 'load'],
			['Course_0_1betaApi', 'updateOrder'],
			['\learning\Course_0_1betaApi', 'updateOrder'],
			['\selling\SaleLib', 'confirm'],
		], self::findCalls($tokens, 0, count($tokens) - 1));

	}

	public function testConstructedCodeIsDeclaredByItsWrittenPart(): void {

		$this->assertTrue(self::isDeclared('accept_*', ['accept_enablestock' => 'Raison']), 'un code construit est déclaré par un code qui commence comme lui');
		$this->assertFalse(self::isDeclared('accept_*', ['no_document' => 'Raison']), 'et pas par un autre');
		$this->assertTrue(self::isDeclared('no_document', ['no_document' => 'Raison']), 'un code écrit est déclaré par lui-même');
		$this->assertFalse(self::isDeclared('no_document', []), 'une déclaration vide ne déclare rien');

	}

}
?>
