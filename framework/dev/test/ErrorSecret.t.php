<?php
namespace dev;

require_once __DIR__.'/../../api/vendor/autoload.php';

/**
 * Le journal des erreurs n'enregistre aucune valeur qui authentifie son porteur.
 *
 * Chaque erreur enregistrait tout `$_COOKIE`, gardé trente jours (`DevSetting::ERROR_KEEP`), lu en
 * clair dans l'écran d'administration et emporté par chaque sauvegarde de la base commune, identifiants
 * de session et cookies `autologin` compris : une valeur recopiée de ce journal reconnectait son porteur
 * tant qu'elle n'avait pas expiré. La clé de reconnexion automatique, alors stockée en clair dans
 * `userUserAuto`, y est hachée depuis (`ChallengeLib::hashToken()`).
 *
 * Le masquage précédent ne visait que `password` et ne remplaçait que dix caractères
 * (`preg_replace([…], '*', $value, 10)`) : un mot de passe plus long laissait sa fin lisible.
 *
 * Une clé se cache par le nom de son paramètre, ou par sa forme quand rien ne la nomme : dans le chemin d'une adresse,
 * dans une adresse encodée, dans la provenance d'une page qui ne la lit pas.
 *
 * Lancement : dev/test package=dev file=ErrorSecret
 */
class ErrorSecretTest extends \Test {

	public function testACookieNeverKeepsItsValue(): void {

		$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('cookie', 'autologin', 'cle.12'), 'le jeton de reconnexion automatique est masqué');
		$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('cookie', 'sessionprod', '0123456789abcdef'), 'l\'identifiant de session est masqué');
		$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('cookie', 'euConsent', 'true'), 'un cookie anodin l\'est aussi, aucune liste de noms n\'ayant à être tenue à jour');

	}

	public function testASecretNameIsHiddenWhateverItsCase(): void {

		foreach(['password', 'oldPassword', 'apiKey', 'remoteKey', 'TOKEN', 'client_secret', 'hash', 'signature', 'x-session-tab', 'invite', 'invitation'] as $name) {
			$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('post', $name, 'valeur'), $name.' est masqué en POST');
		}

		$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('get', 'key', 'toto'), 'la clé d\'un appel distant est masquée en GET');

	}

	public function testAnOrdinaryParameterIsKept(): void {

		$this->assertEquals('322', ErrorPhpLib::hideSecret('get', 'id', '322'), 'un identifiant reste lisible');
		$this->assertEquals(['12', '13'], ErrorPhpLib::hideSecret('post', 'ids', ['12', '13']), 'une valeur composée traverse telle quelle');

	}

	/**
	 * Une clé que rien ne nomme, dans chacune des places où une erreur la recopie. Les clés viennent du produit, ou ont la
	 * longueur la plus courte que `bin2hex()` rend pour un jeton d'adresse.
	 */
	public function testAKeyIsToldByItsShape(): void {

		$token = bin2hex(random_bytes(15));
		$digest = \main\CryptLib::digest('zz', 'user');
		$signature = \main\CryptLib::sign('shopSale:12', 'user');

		$hidden = ErrorPhpLib::HIDDEN_VALUE;

		foreach([
			'dans le chemin' => ['www.ouvretaferme.org/formation/module/'.$token, 'www.ouvretaferme.org/formation/module/'.$hidden],
			'au milieu du chemin' => ['/formation/module/'.$token.'/lecon/12?page=2', '/formation/module/'.$hidden.'/lecon/12?page=2'],
			'une empreinte' => ['/optIn/7/'.$digest, '/optIn/7/'.$hidden],
			'un argument que rien ne déclare' => ['/12/confirmation?reference='.urlencode($signature).'&page=2', '/12/confirmation?reference=shopSale%3A12%3A'.$hidden.'&page=2'],
			'une adresse encodée dans une autre' => ['/connexion?redirect='.urlencode('/12?reference='.urlencode($signature)), '/connexion?redirect='.urlencode('/12?reference=shopSale%3A12%3A').$hidden],
			'le texte d\'un message' => ['La vente '.$signature.' est refusée.', 'La vente shopSale:12:'.$hidden.' est refusée.'],
			'une clé en capitales' => ['/connexion?cle='.strtoupper($digest), '/connexion?cle='.$hidden],
			'une clé sans nom' => ['/12?'.$token, '/12?'.$hidden],
			'deux clés' => [$token.' puis '.$digest, $hidden.' puis '.$hidden],
		] as $place => [$text, $expected]) {
			$this->assertEquals($expected, ErrorPhpLib::hideSecretInUrls($text), $place.' : la clé est masquée, le reste se lit');
		}

		$this->assertEquals('shopSale:12:'.$hidden, ErrorPhpLib::hideSecret('get', 'reference', $signature), 'le paramètre garde ce que la signature signe');
		$this->assertEquals(['a' => ['b' => $hidden], 'c' => '12', $hidden => ''], ErrorPhpLib::hideSecret('post', 'data', ['a' => ['b' => $token], 'c' => '12', $token => '']), 'une clé est masquée dans une valeur composée, nom compris');

	}

	/**
	 * Une clé de l'API, un jeton signé dont rien n'est hexadécimal : son porteur l'envoie dans un en-tête, et peut la
	 * recopier dans l'adresse sous un nom que rien ne déclare.
	 */
	public function testAnApiKeyIsToldByItsShape(): void {

		$key = new \Lcobucci\JWT\Token\Builder(new \Lcobucci\JWT\Encoding\JoseEncoder(), \Lcobucci\JWT\Encoding\ChainedFormatter::default())
			->identifiedBy(bin2hex(random_bytes(40)))
			->relatedTo('12')
			->getToken(new \Lcobucci\JWT\Signer\Hmac\Sha256(), \Lcobucci\JWT\Signer\Key\InMemory::plainText(random_bytes(32)))
			->toString();

		[$header, $payload] = explode('.', $key);

		$hidden = ErrorPhpLib::HIDDEN_VALUE;

		foreach([
			'sous un nom que rien ne déclare' => ['/system?q='.$key.'&limit=2', '/system?q='.$hidden.'&limit=2'],
			'recopiée de son en-tête' => ['/system?Authorization=Bearer%20'.$key, '/system?Authorization=Bearer%20'.$hidden],
			'dans le chemin' => ['/system/'.$key.'/12', '/system/'.$hidden.'/12'],
			'dans une adresse encodée' => ['/connexion?redirect='.urlencode('/system?q='.$key), '/connexion?redirect=%2Fsystem%3Fq%3D'.$hidden],
			'dans une adresse encodée deux fois' => ['/connexion?redirect='.urlencode('/connexion?redirect='.urlencode('/system?q='.$key)), '/connexion?redirect=%2Fconnexion%3Fredirect%3D%252Fsystem%253Fq%253D'.$hidden],
			'dans un message' => ['Clé « '.$key.' » refusée', 'Clé « '.$hidden.' » refusée'],
			'coupée dans sa signature' => ['/system?q='.substr($key, 0, -5), '/system?q='.$hidden],
			'coupée avant sa signature' => ['/system?q='.$header.'.'.substr($payload, 0, 20), '/system?q='.$hidden],
		] as $place => [$text, $expected]) {
			$this->assertEquals($expected, ErrorPhpLib::hideSecretInUrls($text), $place.' : la clé est masquée, le reste se lit');
		}

		$this->assertEquals(['a' => $hidden], ErrorPhpLib::hideSecret('post', 'data', ['a' => $key]), 'une clé est masquée dans une valeur composée');

		// PHP remplace les points d'un nom de paramètre
		parse_str($key, $parameters);
		$this->assertEquals([$hidden => ''], ErrorPhpLib::hideSecret('get', 'data', $parameters), 'une clé envoyée sans nom est masquée dans le nom qu\'elle devient');

	}

	/**
	 * Le secret qui signe les appels d'un webhook, en base64 : ses `+`, `/` et `=` s'échappent dans une adresse.
	 */
	public function testAWebhookSecretIsToldByItsPrefix(): void {

		$secret = \api\WebhookSignatureLib::SECRET_PREFIX.base64_encode("\xfb\xff".random_bytes(\api\WebhookSignatureLib::SECRET_SIZE - 2));

		$this->assertTrue(str_contains($secret, '+') and str_contains($secret, '/') and str_ends_with($secret, '='), 'témoin : le secret porte les trois signes qui s\'échappent');

		$hidden = ErrorPhpLib::HIDDEN_VALUE;

		foreach([
			'sous un nom que rien ne déclare' => ['/system?q='.$secret.'&limit=2', '/system?q='.$hidden.'&limit=2'],
			'échappé' => ['/system?q='.urlencode($secret).'&limit=2', '/system?q='.$hidden.'&limit=2'],
			'dans une adresse encodée' => ['/connexion?redirect='.urlencode('/system?q='.urlencode($secret)), '/connexion?redirect=%2Fsystem%3Fq%3D'.$hidden],
			'dans un message' => ['Secret « '.$secret.' » refusé', 'Secret « '.$hidden.' » refusé'],
		] as $place => [$text, $expected]) {
			$this->assertEquals($expected, ErrorPhpLib::hideSecretInUrls($text), $place.' : le secret est masqué, le reste se lit');
		}

	}

	/**
	 * Ce qui ressemble à une clé et sert à retrouver ce qui a échoué.
	 */
	public function testWhatOpensNothingStaysReadable(): void {

		foreach([
			'le hash d\'un média' => '/communaute/photo/'.bin2hex(random_bytes(10)),
			'un script minifié' => '/minify/b1/'.md5('zz').'.js',
			'sa table des sources' => '/minify/b1/'.md5('zz').'.js.map',
			'une feuille de style minifiée' => '/minify/b1/'.md5('zz').'.css',
			'une adresse électronique' => 'Contact '.md5('zz').'@example.org',
			'un code-barres et une date' => '/12/lot/0376012345678901234567890123?date=2026-12-25',
			'un objet encodé seul' => '/recherche?filtre='.rtrim(base64_encode('{"page":2,"tri":"nom"}'), '=').'.json',
			'un nom de fichier à points' => '/media/keyJardin.eyJardin.webp',
			'un nom propre' => '/media/eyjafjord.eyjafjell.webp',
		] as $label => $text) {
			$this->assertEquals($text, ErrorPhpLib::hideSecretInUrls($text), $label.' reste lisible');
		}

	}

	/**
	 * Le visiteur choisit la longueur de ce qu'il envoie, et l'erreur s'enregistre pendant sa requête : relue depuis chacun
	 * de ses caractères, ou de ses échappements, une telle suite prenait plusieurs secondes.
	 */
	public function testALongSequenceIsReadOnce(): void {

		foreach([
			'une suite hexadécimale' => str_repeat('a', 100000).'@',
			'une suite d\'échappements' => str_repeat('%3A', 40000),
			'une suite de débuts de jeton' => str_repeat('eyJ', 100000),
			'une suite de débuts de jeton séparés' => str_repeat('-eyJ', 1500000),
		] as $label => $text) {

			$start = hrtime(TRUE);

			$this->assertEquals($text, ErrorPhpLib::hideSecretInUrls($text), 'témoin : '.$label.' n\'est pas une clé');
			$this->assertTrue(hrtime(TRUE) - $start < 1e9, $label.' se lit en moins d\'une seconde');

		}

	}

	/**
	 * Un message cite l'URL qui a échoué, signature comprise.
	 *
	 * Erreur de production du 2026-10-02 sur `selling/invoice:doCreate` : pdf.js rendait
	 * `net::ERR_CERT_VERIFIER_CHANGED at https://www.ouvretaferme.org/selling/pdf:getInvoice?id=…&remoteKey=…`,
	 * et le journal gardait la signature en clair alors qu'il masquait le même argument en GET.
	 */
	public function testAUrlInAMessageKeepsNoSecret(): void {

		$this->assertEquals(
			'Error: net::ERR_CERT_VERIFIER_CHANGED at https://www.ouvretaferme.org/selling/pdf:getInvoice?id=42&remoteKey='.ErrorPhpLib::HIDDEN_VALUE,
			ErrorPhpLib::hideSecretInUrls('Error: net::ERR_CERT_VERIFIER_CHANGED at https://www.ouvretaferme.org/selling/pdf:getInvoice?id=42&remoteKey=1791993600-c0ffee'),
			'la signature est masquée, l\'identifiant reste lisible'
		);

		$this->assertEquals(
			'/api/x?token='.ErrorPhpLib::HIDDEN_VALUE.'&page=2 puis /y?apiKey='.ErrorPhpLib::HIDDEN_VALUE,
			ErrorPhpLib::hideSecretInUrls('/api/x?token=abc&page=2 puis /y?apiKey=def'),
			'chaque argument secret est masqué, en tête comme en suite de chaîne, et dans chaque URL du texte'
		);

		$this->assertEquals('Property nature of Element selling\Item is not set', ErrorPhpLib::hideSecretInUrls('Property nature of Element selling\Item is not set'), 'un message sans URL traverse tel quel');

	}

	/**
	 * Le masquage des URL est branché sur la construction de l'erreur, pour le message, la requête et
	 * l'adresse de provenance : le navigateur envoie celle-ci entière, query string comprise, à chaque
	 * requête de même origine, et un lien d'invitation y laissait sa clé.
	 */
	public function testTheBuiltErrorCarriesNoSecretInItsUrls(): void {

		$refererBefore = $_SERVER['HTTP_REFERER'] ?? NULL;
		$_SERVER['HTTP_REFERER'] = 'https://www.ouvretaferme.org/structure/invite?id=7&key=c0ffee-invite';

		try {

			$eError = new Error(['message' => 'PDF not generated at https://www.ouvretaferme.org/selling/pdf:getInvoice?id=42&remoteKey=1791993600-c0ffee']);

			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);

		} finally {

			if($refererBefore === NULL) {
				unset($_SERVER['HTTP_REFERER']);
			} else {
				$_SERVER['HTTP_REFERER'] = $refererBefore;
			}

		}

		$this->assertFalse(str_contains($eError['message'], 'c0ffee'), 'la signature n\'apparaît plus dans le message enregistré');
		$this->assertTrue(str_contains($eError['message'], 'id=42'), 'l\'identifiant y reste');
		$this->assertFalse(str_contains($eError['referer'], 'c0ffee-invite'), 'la clé d\'invitation n\'apparaît plus dans l\'adresse de provenance');
		$this->assertTrue(str_contains($eError['referer'], 'id=7'), 'l\'adresse de provenance garde ce qui ne sert pas à entrer');

	}

	/**
	 * Une page ouverte depuis une commande sans compte ne sait pas que l'adresse précédente en portait la référence.
	 */
	public function testTheBuiltErrorCarriesNoKeyOfThePreviousPage(): void {

		$signature = \main\CryptLib::sign('shopSale:12', 'user');

		$refererBefore = $_SERVER['HTTP_REFERER'] ?? NULL;
		$_SERVER['HTTP_REFERER'] = 'https://boutique.ouvretaferme.org/zz/1/confirmation?reference='.urlencode($signature);

		try {

			$eError = new Error(['message' => 'La commande '.$signature.' est introuvable']);

			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);

		} finally {

			if($refererBefore === NULL) {
				unset($_SERVER['HTTP_REFERER']);
			} else {
				$_SERVER['HTTP_REFERER'] = $refererBefore;
			}

		}

		$this->assertEquals('https://boutique.ouvretaferme.org/zz/1/confirmation?reference=shopSale%3A12%3A'.ErrorPhpLib::HIDDEN_VALUE, $eError['referer'], 'la provenance se lit jusqu\'à la signature');
		$this->assertEquals('La commande shopSale:12:'.ErrorPhpLib::HIDDEN_VALUE.' est introuvable', $eError['message'], 'le message aussi');

	}

	/**
	 * La colonne coupe la provenance : coupée d'abord, une clé à cheval sur la limite n'aurait plus sa forme.
	 */
	public function testAKeyAcrossTheCutOfTheRefererIsHidden(): void {

		$start = 'https://www.ouvretaferme.org/';
		$start .= str_repeat('z', 234 - strlen($start)).'/';

		$refererBefore = $_SERVER['HTTP_REFERER'] ?? NULL;
		$_SERVER['HTTP_REFERER'] = $start.bin2hex(random_bytes(15));

		try {

			$eError = new Error(['message' => 'zz']);

			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);

		} finally {

			if($refererBefore === NULL) {
				unset($_SERVER['HTTP_REFERER']);
			} else {
				$_SERVER['HTTP_REFERER'] = $refererBefore;
			}

		}

		$this->assertEquals($start.ErrorPhpLib::HIDDEN_VALUE, $eError['referer'], 'la clé est masquée avant la coupe à 255 caractères, qui en laisserait vingt');

	}

	/**
	 * Une requête refusée laisse au journal la forme de la requête et le nom de ce qui a échoué,
	 * jamais une valeur écrite : `Database::handleFailure()` met la requête entière dans le message
	 * de l'exception, mot de passe chiffré, jeton ou adresse compris, et MySQL y cite déjà la valeur
	 * qu'il refuse, sans en échapper les apostrophes.
	 */
	public function testASqlErrorKeepsNoValue(): void {

		$cases = [
			"1062 Duplicate entry 'MonJeton2026' for key 'user.email' - Full SQL query: INSERT INTO `user`(`email`, `id`) VALUES('MonJeton2026', 42)"
				=> "1062 Duplicate entry '(hidden)' for key 'user.email' - Full SQL query: INSERT INTO `user`(`email`, `id`) VALUES('(hidden)', 42)",
			"1062 Duplicate entry 'O'Brien' for key 'customer.name' - Full SQL query: INSERT INTO c VALUES('O\\'Brien')"
				=> "1062 Duplicate entry '(hidden)' for key 'customer.name' - Full SQL query: INSERT INTO c VALUES('(hidden)')",
			"1054 Unknown column 'tokenx' in 'field list' - Full SQL query: SELECT tokenx FROM t WHERE token = 'MonJeton2026'"
				=> "1054 Unknown column 'tokenx' in 'field list' - Full SQL query: SELECT tokenx FROM t WHERE token = '(hidden)'",
			"1064 You have an error in your SQL syntax near 'password = 'MonMotDePasse2026'' at line 1 - Full SQL query: SELECT 1 WHERE password = 'MonMotDePasse2026'"
				=> "1064 You have an error in your SQL syntax near '(hidden)' at line 1 - Full SQL query: SELECT 1 WHERE password = '(hidden)'",
			"1366 Incorrect string value: 'MonJeton2026' for column 'name' at row 1"
				=> "1366 Incorrect string value: '(hidden)' for column 'name' at row 1",
			"1525 Incorrect DATETIME value: 'l'adresse MonJeton2026'"
				=> "1525 Incorrect DATETIME value: '(hidden)'",
			"1525 Incorrect DATE value: 'MonJeton2026\\'"
				=> "1525 Incorrect DATE value: '(hidden)'",
			"1411 Incorrect string value: 'l'adresse MonJeton2026' for function uuid_to_bin"
				=> "1411 Incorrect string value: '(hidden)' for function uuid_to_bin",
			"1366 Incorrect integer value: 'l'adresse MonJeton2026' for column 'total' at row 1"
				=> "1366 Incorrect integer value: '(hidden)' for column 'total' at row 1",
			"1146 Table 'dev_ouvretaferme.x' doesn't exist"
				=> "1146 Table 'dev_ouvretaferme.x' doesn't exist",
			"1364 Field 'name' doesn't have a default value - Full SQL query: INSERT INTO c VALUES('MonJeton2026')"
				=> "1364 Field 'name' doesn't have a default value - Full SQL query: INSERT INTO c VALUES('(hidden)')",
			"3819 Check constraint 'user_chk_1' is violated."
				=> "3819 Check constraint 'user_chk_1' is violated.",
			"1406 Data too long for column 'name' at row 1 - Full SQL query: INSERT INTO c VALUES(42, 'MonJeton2026', 'l\\'adresse de Mon"
				=> "1406 Data too long for column 'name' at row 1 - Full SQL query: INSERT INTO c VALUES(42, '(hidden)', '(hidden)'",
		];

		foreach($cases as $message => $expected) {
			$this->assertEquals($expected, ErrorPhpLib::hideSqlValues($message), 'valeurs remplacées, noms et nombres gardés : '.$expected);
		}

	}

	/** Un texte de 200 000 caractères arrêtait la lecture de la requête, et le message perdait la ligne visée avec elle. */
	public function testALongValueLeavesTheStatementReadable(): void {

		$message = " - Full SQL query: UPDATE `news` SET `content` = '".str_repeat("l\\'adresse ", 20000)."' WHERE `id` = 42";

		$this->assertEquals(" - Full SQL query: UPDATE `news` SET `content` = '(hidden)' WHERE `id` = 42", ErrorPhpLib::hideSqlValues($message));

	}

	/**
	 * L'erreur telle que le produit la journalise : `ModuleModel` relance une écriture refusée sous une autre classe
	 * que celle de la base, et un `catch` qui appelle `trigger_error()` n'en garde que le texte.
	 */
	public function testAWriteRefusedThroughTheOrmCarriesNoValue(): void {

		$caught = NULL;

		// La colonne n'existe pas : la base refuse la requête sans rien écrire
		try {
			\user\User::model()
				->whereId(-1)
				->update(['zzColumn' => 'https://exemple.test/?token=Mon\'Jeton2026', 'zzOther' => 'MonMotDePasse2026']);
		} catch(\ModuleException $e) {
			$caught = $e;
		}

		$this->assertTrue(str_contains($caught?->getMessage() ?? '', 'MonMotDePasse2026'), 'le message de l\'exception porte la valeur');

		foreach([
			['message' => $caught->getMessage(), 'class' => $caught::class],
			['message' => 'Invoice #12 not generated: '.$caught->getMessage(), 'class' => NULL],
		] as $error) {

			$message = $this->buildMessage(ENV_PROD, $error);

			$this->assertFalse(str_contains($message, 'Jeton2026'), 'l\'adresse écrite n\'apparait plus');
			$this->assertFalse(str_contains($message, 'MonMotDePasse2026'), 'la valeur qui la suit non plus');
			$this->assertTrue(str_contains($message, "Unknown column 'zzColumn'"), 'la colonne refusée y reste');
			$this->assertTrue(str_contains($message, '`id` = -1'), 'la ligne visée y reste');

		}

		$this->assertTrue(str_starts_with($message, 'Invoice #12 not generated: '), 'le texte de l\'appelant y reste');

	}

	/**
	 * Une lecture refusée sort de PDO, dont le message n'a pas la requête mais cite la valeur, et un appelant peut
	 * couper la requête d'une écriture refusée. Ce qu'il écrit devant n'est pas une citation, apostrophe comprise.
	 */
	public function testAnErrorWithoutItsStatementCarriesNoValue(): void {

		$cases = [
			"Lecture de l'import #7 : SQLSTATE[22007]: Invalid datetime format: 1292 Truncated incorrect DOUBLE value: 'l'adresse MonJeton2026'"
				=> "Lecture de l'import #7 : SQLSTATE[22007]: Invalid datetime format: 1292 Truncated incorrect DOUBLE value: '(hidden)'",
			"SQL error: Duplicate entry 'MonJeton2026' for key 'user.email'"
				=> "SQL error: Duplicate entry '(hidden)' for key 'user.email'",
		];

		foreach($cases as $message => $expected) {
			$this->assertEquals($expected, $this->buildMessage(ENV_PROD, ['message' => $message, 'class' => NULL]));
		}

	}

	private function buildMessage(string $mode, array $error): string {

		$eError = new Error($error);

		try {
			ErrorPhpLib::setMode($mode);
			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);
		} finally {
			ErrorPhpLib::setMode(LIME_ENV);
		}

		return $eError['message'];

	}

	/**
	 * Le masquage est branché hors de la dev sur l'erreur d'une requête, et sur elle seule : le message d'une
	 * autre exception peut citer entre apostrophes ce qui sert à la lire, un nom de classe ou de fichier.
	 */
	public function testTheBuiltErrorOfAQueryCarriesNoValue(): void {

		$message = "1062 Duplicate entry 'MonJeton2026' for key 'user.email' - Full SQL query: UPDATE `user` SET `email` = 'MonJeton2026' WHERE `id` = 42";

		$eError = new Error(['message' => $message, 'class' => \QueryDatabaseException::class]);
		$eErrorOther = new Error(['message' => "Class 'shop\\Foo' not found", 'class' => \Error::class]);

		try {
			ErrorPhpLib::setMode(ENV_PROD);
			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);
			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eErrorOther);
		} finally {
			ErrorPhpLib::setMode(LIME_ENV);
		}

		$this->assertFalse(str_contains($eError['message'], 'MonJeton2026'), 'la valeur n\'apparaît plus dans le message enregistré');
		$this->assertTrue(str_contains($eError['message'], "for key 'user.email'"), 'l\'index refusé y reste');
		$this->assertTrue(str_contains($eError['message'], '`id` = 42'), 'la ligne visée y reste');

		$this->assertEquals("Class 'shop\\Foo' not found", $eErrorOther['message'], 'une autre exception garde son message');

	}

	/** En dev, la base qui manque ou la valeur refusée se lisent : l'erreur n'y sert qu'à corriger. */
	public function testTheBuiltErrorOfAQueryIsReadableInDev(): void {

		$message = "SQLSTATE[42000]: 1049 Unknown database 'dev_zztest'";

		$eError = new Error(['message' => $message, 'class' => \PDOException::class]);

		try {
			ErrorPhpLib::setMode(ENV_DEV);
			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);
		} finally {
			ErrorPhpLib::setMode(LIME_ENV);
		}

		$this->assertEquals($message, $eError['message'], 'le nom de la base reste lisible');

	}

	/**
	 * Un nom déclaré par une page est caché comme un nom de secret, par `hideSecret()` elle-même,
	 * que le journal des actions d'administration appelle aussi, et pour la seule requête : la liste
	 * survit au processus, qui en joue plusieurs en ligne de commande.
	 */
	public function testAHiddenParameterIsHiddenOnlyOnceDeclared(): void {

		$url = 'https://hooks.exemple.fr/a';

		$this->assertEquals($url, ErrorPhpLib::hideSecret('post', 'url', $url), 'url n\'est pas un nom de secret');

		ErrorPhpLib::hideParameter('url');

		try {
			$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('post', 'url', $url), 'le nom déclaré est caché');
			$this->assertEquals($url, ErrorPhpLib::hideSecret('post', 'urlBack', $url), 'un autre nom reste en clair');
		} finally {
			ErrorPhpLib::resetHiddenParameters();
		}

		$this->assertEquals($url, ErrorPhpLib::hideSecret('post', 'url', $url), 'la déclaration est oubliée');

	}

	/**
	 * Un nom déclaré par une page est caché dans les adresses comme dans les paramètres : le retour d'une
	 * autorisation porte son `code` dans l'adresse, que la requête et l'adresse de provenance gardent entière.
	 */
	public function testADeclaredNameIsHiddenInTheUrls(): void {

		$url = 'www.ouvretaferme.org/integration/stripe/connect?scope=read_write&code=ac_c0ffee&state=zz';

		$this->assertEquals($url, ErrorPhpLib::hideSecretInUrls($url), 'code n\'est pas un nom de secret');

		// `package` est dans l'adresse de cette commande, que l'erreur construite garde comme requête
		ErrorPhpLib::hideParameter('code', 'package');

		try {

			$this->assertEquals(
				'www.ouvretaferme.org/integration/stripe/connect?scope=read_write&code='.ErrorPhpLib::HIDDEN_VALUE.'&state=zz',
				ErrorPhpLib::hideSecretInUrls($url),
				'le nom déclaré est caché dans l\'adresse, les autres y restent'
			);

			$eError = new Error(['message' => 'zz']);
			new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);

		} finally {
			ErrorPhpLib::resetHiddenParameters();
		}

		$this->assertTrue(str_contains($eError['request'], 'package='.ErrorPhpLib::HIDDEN_VALUE), 'la requête enregistrée cache le nom déclaré');
		$this->assertEquals($url, ErrorPhpLib::hideSecretInUrls($url), 'la déclaration est oubliée');

	}

	/**
	 * Un connecteur recopie dans son message les paramètres qu'il a envoyés, en JSON : la banque qui refuse l'échange
	 * d'un code laissait ce code au journal, que l'adresse et les paramètres cachaient déjà.
	 */
	public function testTheJsonOfAMessageKeepsNoSecret(): void {

		$hidden = ErrorPhpLib::HIDDEN_VALUE;

		$cases = [
			'le code déclaré par la page' => ['Request: sessions. Params: {"code":"c0ffee-1"}', 'Request: sessions. Params: {"code":"'.$hidden.'"}'],
			'un nom de secret, sans déclaration' => ['{"access_token":"c0ffee","expires_in":3600}', '{"access_token":"'.$hidden.'","expires_in":3600}'],
			'des espaces et un guillemet dans la valeur' => ['{"client_secret" : "c0f\\"fee", "id": 42}', '{"client_secret":"'.$hidden.'", "id": 42}'],
			'une valeur sans guillemets' => ['{"id":42,"token":1791993600}', '{"id":42,"token":"'.$hidden.'"}'],
			'un secret dans un objet' => ['{"client":{"id":42,"secret":"c0ffee"}}', '{"client":{"id":42,"secret":"'.$hidden.'"}}'],
			'une valeur coupée' => ['Params: {"id":42,"code":"c0ffee', 'Params: {"id":42,"code":"'.$hidden.'"'],
			'un texte sans secret' => ['{"message":"Session is closed","codePostal":"63000"}', '{"message":"Session is closed","codePostal":"63000"}'],
		];

		ErrorPhpLib::hideParameter('code');

		try {

			foreach($cases as $label => [$message, $expected]) {

				$eError = new Error(['message' => $message]);
				new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);

				$this->assertEquals($expected, $eError['message'], $label);

			}

		} finally {
			ErrorPhpLib::resetHiddenParameters();
		}

		$eError = new Error(['message' => 'Params: {"code":"zz"}']);
		new \ReflectionMethod(ErrorPhpLib::class, 'buildMore')->invoke(NULL, $eError);

		$this->assertEquals('Params: {"code":"zz"}', $eError['message'], 'sans déclaration, le code d\'une écriture reste lisible');

	}

	/**
	 * L'échange de l'API reçoit le code d'autorisation et son vérificateur sans les nommer, league les lisant dans
	 * le corps posté : `HiddenCodeSentinel` ne peut pas les y voir.
	 */
	public function testTheTokenExchangeHidesItsCode(): void {

		$names = ['code', 'code_verifier'];
		$hide = fn() => array_map(fn(string $name) => ErrorPhpLib::hideSecret('post', $name, 'zz'), $names);

		$this->assertEquals(['zz', 'zz'], $hide(), 'aucun des deux n\'est un nom de secret');

		\Page::includeFile(\Package::getPath('api').'/page/token.p.php');

		try {
			$this->assertEquals([ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::HIDDEN_VALUE], $hide(), 'la page cache les deux');
		} finally {
			ErrorPhpLib::resetHiddenParameters();
		}

	}

	/**
	 * Une page jouée une seconde fois dans le processus cache de nouveau ce qu'elle déclare, la déclaration
	 * oubliée entre les deux : `require_once` ne rejoue pas le haut du fichier, `Page::includeFile()` la
	 * rejoue par `hideParametersOf()`.
	 */
	public function testAPageDeclaresAgainOnEachRun(): void {

		$url = 'https://hooks.exemple.fr/a';
		$file = tempnam(sys_get_temp_dir(), 'page');

		file_put_contents($file, '<?php \\dev\\ErrorPhpLib::hideParameter(\'url\');');

		try {

			require_once $file;
			ErrorPhpLib::resetHiddenParameters();

			$this->assertEquals($url, ErrorPhpLib::hideSecret('post', 'url', $url), 'témoin : la déclaration est oubliée entre deux pages');

			ErrorPhpLib::hideParametersOf($file);

			$this->assertEquals(ErrorPhpLib::HIDDEN_VALUE, ErrorPhpLib::hideSecret('post', 'url', $url), 'la page rejouée cache de nouveau son nom');

		} finally {
			ErrorPhpLib::resetHiddenParameters();
			unlink($file);
		}

	}

	/**
	 * Une trace dit ce qu'était chaque argument, jamais ce qu'il contenait.
	 *
	 * `buildTrace()` posait la clé `args` quand la propriété du module s'appelle `arguments` : la clé
	 * inconnue était jetée sans bruit à l'insertion, et la colonne est restée vide sur ses 112 728
	 * lignes depuis l'import du cadriciel (`0d79b3a6c`, 17/06/2025). D'où la comparaison aux
	 * propriétés du module plutôt qu'au nom écrit en dur : c'est ce décalage-là qui doit échouer.
	 */
	public function testATraceDescribesItsArgumentsWithoutTheirValues(): void {

		$trace = [
			[
				'file' => '/a.php',
				'line' => 12,
				'class' => 'user\ConnectionLib',
				'function' => 'doLogIn',
				'args' => ['jean@exemple.fr', 'MonMotDePasse2026', NULL, 12, ['a', 'b'], new \user\User()],
			],
		];

		$method = new \ReflectionMethod(ErrorPhpLib::class, 'buildTrace');
		$eErrorTrace = $method->invoke(NULL, new Error(['class' => NULL]), $trace)[0];

		$this->assertEquals(
			['string(15)', 'string(17)', 'null', 'int', 'array(2)', 'user\User'],
			unserialize($eErrorTrace['arguments']),
			'chaque argument est décrit par son type et sa taille, et le mot de passe n\'apparaît pas'
		);

		$this->assertEquals(
			[],
			array_diff(array_keys($eErrorTrace), ErrorTrace::model()->getProperties()),
			'chaque clé construite est une propriété du module, sans quoi elle est jetée sans bruit à l\'insertion'
		);

	}

	/**
	 * La trace affichée porte les arguments décrits, et jamais ceux d'un `debug_backtrace()` brut :
	 * les panneaux SQL et cache en passent un tel quel, avec les valeurs dedans.
	 */
	public function testTheDisplayedTraceShowsDescriptionsOnly(): void {

		$described = [['file' => '/a.php', 'line' => 12, 'class' => 'X', 'function' => 'y', 'arguments' => serialize(['int', 'string(4)'])]];

		$this->assertTrue(str_contains(TraceLib::getHttp($described), 'X::y(int, string(4))'), 'les arguments décrits sont affichés');

		$raw = [['file' => '/a.php', 'line' => 12, 'class' => 'X', 'function' => 'y', 'args' => ['MonMotDePasse2026']]];

		$this->assertTrue(str_contains(TraceLib::getHttp($raw), 'X::y()'), 'un backtrace brut n\'affiche aucun argument');
		$this->assertFalse(str_contains(TraceLib::getHttp($raw), 'MonMotDePasse2026'), 'sa valeur n\'apparaît nulle part');

	}

	/**
	 * Le masquage est branché sur la construction, et non seulement disponible : la collection est
	 * relue comme l'écran d'administration la relit, par `unserialize()`.
	 */
	public function testTheBuiltParametersCarryNoSecret(): void {

		[$get, $post, $cookie] = [$_GET, $_POST, $_COOKIE];

		$_GET = ['id' => '322', 'reference' => \main\CryptLib::sign('shopSale:12', 'user'), bin2hex(random_bytes(15)) => ''];
		$_POST = ['password' => 'MonMotDePasse2026'];
		$_COOKIE = ['sessionprod' => '0123456789abcdef', 'autologin' => 'cle.12'];

		$method = new \ReflectionMethod(ErrorPhpLib::class, 'buildParameter');
		$cErrorParameter = $method->invoke(NULL, new Error());

		$values = [];

		foreach($cErrorParameter as $eErrorParameter) {
			$values[$eErrorParameter['type'].'.'.$eErrorParameter['name']] = unserialize($eErrorParameter['value']);
		}

		[$_GET, $_POST, $_COOKIE] = [$get, $post, $cookie];

		$this->assertEquals(
			[
				'get.id' => '322',
				'get.reference' => 'shopSale:12:'.ErrorPhpLib::HIDDEN_VALUE,
				'get.'.ErrorPhpLib::HIDDEN_VALUE => '',
				'post.password' => ErrorPhpLib::HIDDEN_VALUE,
				'cookie.sessionprod' => ErrorPhpLib::HIDDEN_VALUE,
				'cookie.autologin' => ErrorPhpLib::HIDDEN_VALUE,
			],
			$values,
			'les six paramètres sont enregistrés, seul celui qui n\'authentifie rien se lit en entier'
		);

	}

}
?>
