<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Ce que le journal des erreurs garde d'une requête refusée, relu en base après une route rejouée (`PageReplayFixture`).
 * La page est incluse et refuse comme pour un navigateur : le test ne construit pas l'erreur lui-même.
 *
 * La classe qui l'emploie annule ce que le journal a reçu : sa transaction est celle de `\dev\Error::model()`.
 */
trait ErrorLogFixture {

	use PageReplayFixture;

	/**
	 * La requête est refusée, et rien de ce que le journal en garde ne porte la signature de `$reference`
	 * (`\main\CryptLib::sign()`). Ce qu'elle signe se lit encore dans le paramètre, l'adresse et la provenance : son numéro
	 * retrouve la commande ou le lien qui a échoué.
	 */
	protected function assertSignatureHiddenFromLog(string $path, string $method, string $name, string $reference): void {

		$label = $method.' '.$path;

		$position = strrpos($reference, ':') + 1;
		$signed = substr($reference, 0, $position);
		$signature = substr($reference, $position);

		$address = 'zz'.bin2hex(random_bytes(8)).'.example'.$path.'?'.$name.'=';
		$addressLogged = $address.urlencode($signed).\dev\ErrorPhpLib::HIDDEN_VALUE;

		// Un nom déclaré par une page jouée avant celle-ci masquerait tout le paramètre, numéro compris
		\dev\ErrorPhpLib::resetHiddenParameters();

		// Le plafond d'erreurs par page (`DevSetting::ERROR_SAVE_MAX`) compte tout le processus, qu'une passe partage entre
		// ses classes
		new \ReflectionProperty(\dev\ErrorPhpLib::class, 'count')->setValue(NULL, 0);

		// `LIME_REQUEST` est une constante du processus : l'adresse entre par l'hôte, que le journal écrit devant elle
		$thrown = $this->replayPage($path, NULL, $method, new \user\User(), [], [$name => $reference], server: [
			'HTTP_HOST' => $address.urlencode($reference),
			'HTTP_REFERER' => 'https://'.$address.urlencode($reference),
		]);

		$cError = \dev\Error::model()
			->select(['id', 'message', 'request', 'referer'])
			->whereReferer('LIKE', 'https://'.$address.'%')
			->getCollection();

		$this->assertTrue($cError->notEmpty(), $label.' : le refus est au journal, reçu '.$this->describeThrown($thrown));

		foreach($cError as $eError) {

			$parameters = [];

			foreach(\dev\ErrorParameter::model()->select(['name', 'value'])->whereError($eError)->getCollection() as $eErrorParameter) {
				$parameters[$eErrorParameter['name']] = unserialize($eErrorParameter['value'], ['allowed_classes' => FALSE]);
			}

			$this->assertEquals($signed.\dev\ErrorPhpLib::HIDDEN_VALUE, $parameters[$name] ?? NULL, $label.' : le paramètre `'.$name.'` se lit jusqu\'à la signature');
			$this->assertEquals('https://'.$addressLogged, $eError['referer'], $label.' : la provenance se lit jusqu\'à la signature');
			$this->assertTrue(str_starts_with($eError['request'], $addressLogged), $label.' : l\'adresse se lit jusqu\'à la signature, reçu '.$eError['request']);
			$this->assertFalse(str_contains(serialize([$eError['message'], $eError['request'], $eError['referer'], $parameters]), $signature), $label.' : la signature n\'est nulle part dans la ligne');

		}

	}

}
?>
