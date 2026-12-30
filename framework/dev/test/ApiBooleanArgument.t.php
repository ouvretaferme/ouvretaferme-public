<?php
namespace dev;

/**
 * Un argument booléen se lit dans une adresse comme la référence le publie, `true` ou `false`, et aussi `1` ou `0`.
 * Avant, `true` y était refusé en 400 : un client engendré depuis la référence ne pouvait poser aucun de ces filtres.
 *
 * Les cas passent par une route sonde qui rend ce qu'elle a lu. Les routes du produit passent par ApiListFilterTour.
 *
 * Lancement : dev/test package=dev file=ApiBooleanArgument
 */
class ApiBooleanArgumentTest extends ApiTest {

	const ROUTE = 'devBooleanArgumentProbeAi';

	protected function getTransactionModel(): \ModuleModel {
		return new \api\LogModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setProbeRoutes(fn(string $method) => [
			'requestMethod' => $method,
			'requestRoute' => self::ROUTE,
			'class' => ApiBooleanArgumentProbe::class,
			'id' => FALSE,
			'callback' => fn(\ApiData $data) => $data->push('read', array_map(fn(string $name) => $data->get('?'.$name), ['mask' => 'mask', 'property' => 'property', 'label' => 'label'])),
			'arguments' => [
				'?mask' => new \FilterValidator('bool'),
				'?property' => \payment\Method::getValidator('online'),
				'?label' => new \FilterValidator('text8'),
			],
			'scope' => 'general:read',
			'reference' => TRUE
		]);

	}

	/** La route ne survit pas au cas : le registre est statique, les tests suivants la verraient. */
	public function tearDown(): void {

		$this->setProbeRoutes(fn() => NULL);

		parent::tearDown();

	}

	/** Que l'argument se juge par un masque ou par la propriété d'un module, en lecture comme en suppression. */
	public function testEveryWritingIsRead(): void {

		foreach(['GET', 'DELETE'] as $method) {
			foreach(['mask', 'property'] as $name) {
				foreach([['true', TRUE], ['false', FALSE], ['1', TRUE], ['0', FALSE], [NULL, NULL]] as [$text, $expected]) {

					$response = $this->callApi($method, self::ROUTE, get: ($text === NULL) ? [] : [$name => $text]);
					$label = $method.' '.$name.' '.var_export($text, TRUE);

					$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
					$this->assertEquals($expected, $response['body']['read'][$name] ?? NULL, $label);

				}
			}
		}

	}

	/** Un autre mot reste refusé sous le nom de l'argument, au lieu de valoir faux ou absent. */
	public function testAnotherWordIsRefused(): void {

		foreach(['mask' => 'mask.check', 'property' => 'Method::property.check'] as $name => $code) {
			foreach(['TRUE', 'oui', 'null', '2'] as $text) {

				$response = $this->callApi('GET', self::ROUTE, get: [$name => $text]);

				$this->assertEquals(400, $response['status'], $name.' '.$text);
				$this->assertEquals([$code], is_array($response['body']) ? array_column($response['body'], 'code') : [], $name.' '.$text);

			}
		}

	}

	/** Un argument de texte garde le mot. */
	public function testATextKeepsTheWord(): void {

		foreach(['true', 'false'] as $text) {

			$response = $this->callApi('GET', self::ROUTE, get: ['label' => $text]);

			$this->assertEquals([200, $text], [$response['status'], $response['body']['read']['label'] ?? NULL], $text);

		}

	}

	/**
	 * \Api::$routes est privée : l'y écrire fait passer la sonde par le vrai \ApiRoute::run() sans exposer
	 * de ressource (même procédé qu'ApiArgumentRangeTest). NULL retire la route.
	 */
	private function setProbeRoutes(\Closure $get): void {

		$property = new \ReflectionProperty(\Api::class, 'routes');

		$routes = $property->getValue();

		foreach(['GET', 'DELETE'] as $method) {

			$route = $get($method);

			if($route === NULL) {
				unset($routes[$method][self::ROUTE]);
			} else {
				$routes[$method][self::ROUTE] = $route;
			}

		}

		$property->setValue(NULL, $routes);

	}

}

/** La ressource de la sonde, sans module : elle ne lit que ses arguments. */
class ApiBooleanArgumentProbe extends \Api {

	public string $scopeName = 'general';

}
?>
