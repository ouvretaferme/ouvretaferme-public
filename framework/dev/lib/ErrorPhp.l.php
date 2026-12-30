<?php
namespace dev;

/**
 * Error library
 */
class ErrorPhpLib {

	/**
	 * Replaces the value of a parameter holding a secret. Serialized like any other value, the
	 * administration screen passing them all to `unserialize()`.
	 */
	const HIDDEN_VALUE = '(hidden)';

	/**
	 * Names whose value authenticates its bearer or opens a route. `key` also catches `keyword`,
	 * which costs one unreadable parameter where missing an `apiKey` costs an account. `session`
	 * catches the field a form posted outside ajax carries from a tab with its own session.
	 */
	const SECRET_NAME = '/password|passwd|secret|token|key|hash|signature|credential|session|invit/i';

	/**
	 * What a key of the software looks like, whatever carries it: the path of an address, an address
	 * written inside another one, the referer of a page that knows nothing of it. A hexadecimal token
	 * that opens an address has thirty characters at least, a digest or a signature of `CryptLib`
	 * thirty-two or more, when the hash of a media has twenty. Public identifiers of that length are
	 * lost too, such as the fingerprint of a commit or the `client_id` of an OAuth application.
	 *
	 * The two digits of a `%3A` before the key are not part of it, and a match starts nowhere else
	 * inside a sequence, which would read a long one again from each of its characters. The name of a
	 * minified file is as long, and its extension tells it apart. A sequence followed by an `@`
	 * stays: a reader that masks e-mail addresses finds one by its name and its domain together.
	 *
	 * Two keys are not hexadecimal. An API key is a JSON Web Token, runs of base64 joined by dots: the
	 * first two each encode a JSON object, whose `{"` and the letter after it always read `eyJ`. Cut
	 * anywhere after that, it is hidden all the same. PHP writes its dots `_` in the name of a parameter.
	 * The secret of a webhook tells itself by its prefix. Both start where a word does, for the same
	 * reason as above, and a header is read over 200 characters at most.
	 */
	const SECRET_SHAPE = '/'.
		'(?:%(?:25)*+[0-9a-f]{2}|(?<![0-9a-f]))\K[0-9a-f]{30,}+(?!\.(?:js|css)\b|@)|'.
		'(?:%(?:25)*+[0-9a-f]{2}|(?<![\w-]))\K(?:'.
			'(?-i:eyJ)[\w-]{1,200}?[._](?-i:eyJ)[\w-]*+(?:\.[\w-]*+)?|'.
			'whsec_(?:[\w+\/=-]|%(?:25)*+(?:2b|2f|3d))++'.
		')'.
		'/i';

	/**
	 * What `Database::handleFailure()` writes between MySQL's message and the statement it refused.
	 */
	const SQL_STATEMENT = ' - Full SQL query: ';

	/**
	 * What the message of a refused SQL query carries, whoever reports it: the statement, the prefix of
	 * PDO, the prefix of `ModuleModel`.
	 */
	const SQL_MARKS = [self::SQL_STATEMENT, 'SQLSTATE[', 'SQL error: '];

	/**
	 * Names a page declares secret for the rest of the request, on top of `SECRET_NAME`, which cannot
	 * take a name such as `url` without hiding every address of every page.
	 */
	private static array $hiddenNames = [];

	/**
	 * The names each page file declared, by its path: `require_once` plays the top of a file once per
	 * process, and a command line runs the same page several times (`hideParametersOf()`).
	 */
	private static array $hiddenNamesByFile = [];

	private static $count = 0;
	private static $list = [];

	private static $mode = LIME_ENV;

	/**
	 * Create an exception from a PHP error
	 * If set to TRUE, error is not saved in the database
	 *
	 * @var bool
	 */
	public static $createExceptionFromError = FALSE;

	/**
	 * Do nothing from a PHP error
	 *
	 * @var bool
	 */
	public static $doNothingFromError = FALSE;

	/**
	 * Save errors in the database ?
	 *
	 * @var bool
	 */
	public static $saveError = TRUE;

	/**
	 * Override user that triggered the error
	 *
	 * @var bool
	 */
	public static $overrideUser = NULL;

	/**
	 * Change error handler mode
	 * Default is LIME_ENV
	 *
	 */
	public static function setMode(string $mode) {
		self::$mode = $mode;
	}

	/**
	 * La trace d'une erreur porte les chemins du serveur, les paramètres et le SQL : seule la dev la montre
	 * à l'écran, tout autre environnement peut être ouvert au public, la démonstration comprise.
	 */
	public static function isDebug(string $mode, ?string $requestedWith): bool {
		return ($mode === ENV_DEV or $requestedWith === 'cli');
	}

	/**
	 * Specify if we have to create an exception from a PHP error
	 */
	public static function createExceptionFromError($status) {
		self::$createExceptionFromError = $status;
	}

	/**
	 * Specify if we have to do nothing from a PHP error
	 */
	public static function doNothingFromError($status) {
		self::$doNothingFromError = $status;
	}

	public static function saveError($status) {
		self::$saveError = $status;
	}

	/**
	 * Handle an error or an exception
	 * See handleException() and handleError() for more details
	 *
	 */
	public static function handle(...$arguments) {

		switch(func_num_args()) {

			// Exception
			case 1 :
				return ErrorPhpLib::handleException(...$arguments);

			// Error
			case 5 :
				return ErrorPhpLib::handleError(...$arguments);

		}

	}

	/**
	 * Display a backtrace as an error
	 */
	public static function handleFromBacktrace(array $backtrace, string $message = '') {

		return ErrorPhpLib::handleError(Error::UNEXPECTED, NULL, (string)$message, $backtrace[0]['file'], $backtrace[0]['line'], array_slice($backtrace, 1));

	}

	/**
	 * Handle an exception
	 */
	public static function handleException(\Throwable $e): void {

		if($e instanceof \IntegrityException) {
			self::handleIntegrity($e->getMessage(), $e->getData());
			return;
		}

		$eError = new Error([
			'message' => $e->getMessage(),
			'line' => $e->getLine(),
			'file' => $e->getFile(),
			'class' => get_class($e),
			'code' => $e->getCode(),
			'method' => \Route::getRequestMethod(),
			'type' => Error::EXCEPTION,
			'device' => \util\DeviceLib::get(),
		]);
		self::buildMore($eError);

		$cErrorTrace = self::buildTrace($eError, $e->getTrace());
		$cErrorParameter = self::buildParameter($eError);

		if(self::$saveError) {
			self::handleProduction($eError, $cErrorTrace, $cErrorParameter);
		}

		if(self::isDebug(self::$mode, \Route::getRequestedWith())) {
			self::handleDebug($eError, $cErrorTrace, $cErrorParameter);
		}

	}


	/**
	 * Handle an integrity error
	 */
	public static function handleIntegrity(string $message, array $data) {

		$eError = new Error([
			'message' => $message,
			'data' => $data,
			'type' => Error::INTEGRITY,
		]);

		self::buildMore($eError);

		if(self::$saveError) {
			self::handleProduction($eError, new \Collection(), new \Collection());
		}

		if(self::isDebug(self::$mode, \Route::getRequestedWith())) {
			self::handleDebug($eError, new \Collection(), new \Collection());
		}

	}

	/**
	 * Handle a PHP error
	 */
	public static function handleError(string $type, ?int $code, string $message, ?string $file = NULL, ?string $line = NULL, ?array $trace = NULL, bool $deprecated = FALSE) {

		// Exclude errors with iconv(), getimagesize()
		if(
			strpos($message, 'iconv()') !== FALSE or
			strpos($message, 'getimagesize()') !== FALSE
		) {
			return;
		}

		if(self::$doNothingFromError) {
			return;
		}

		if(self::$createExceptionFromError) {
			throw new \Exception($message.' in '.$file.' on line '.$line);
		}

		$eError = new Error([
			'message' => $message,
			'line' => $line,
			'class' => NULL,
			'file' => $file === NULL ? NULL : substr($file, strlen(LIME_DIRECTORY)),
			'code' => self::getCode($code),
			'method' => \Route::getRequestMethod(),
			'type' => $type,
			'device' => \util\DeviceLib::get(),
			'deprecated' => $deprecated
		]);

		if($deprecated) {
			$eError['status'] = Error::CLOSE;
		} else {
			$eError['status'] = Error::OPEN;
		}

		self::buildMore($eError);

		if($trace === NULL) {
			$trace = array_slice(debug_backtrace(FALSE, 50), 3);
		}

		$cErrorTrace = self::buildTrace($eError, $trace);
		$cErrorParameter = self::buildParameter($eError);

		if(self::$saveError) {
			self::handleProduction($eError, $cErrorTrace, $cErrorParameter);
		}

		if(
			self::isDebug(self::$mode, \Route::getRequestedWith()) and
			$code !== E_ERROR
		) {
			self::handleDebug($eError, $cErrorTrace, $cErrorParameter);
		}

	}

	/**
	 * Get an error code from a PHP error code
	 */
	public static function getCode(?int $phpCode = NULL): string {

		switch($phpCode) {

			case E_ERROR :
			case E_CORE_ERROR :
				return 'Fatal';

			case E_USER_WARNING :
			case E_CORE_WARNING :
			case E_WARNING :
				return 'Warning';

			case E_USER_NOTICE :
			case E_NOTICE :
			case E_DEPRECATED :
				return 'Notice';

			default :
				return 'Other error';

		}

	}

	/**
	 * Delete old errors
	 *
	 */
	public static function clean() {

		$eError = Error::model()
			->select(['id', 'createdAt'])
			->where('createdAt < NOW() - INTERVAL '.DevSetting::ERROR_KEEP.' DAY')
			->sort(['createdAt' => SORT_DESC])
			->get();

		if($eError->notEmpty()) {

			ErrorParameter::model()
				->where('error <= '.$eError['id'])
				->delete();

			ErrorTrace::model()
				->where('error <= '.$eError['id'])
				->delete();

			Error::model()
				->where('id <= '.$eError['id'])
				->delete();

		}

	}

	/**
	 * Returns number of errors found
	 *
	 * @return int;
	 */
	public static function countErrors(): int {
		return self::$count;
	}

	/**
	 * Returns a list of errors found
	 *
	 * @return int;
	 */
	public static function listErrors(): array {
		return self::$list;
	}

	private static function handleProduction(Error $eError, \Collection $cErrorTrace, \Collection $cErrorParameter) {

		if(self::$doNothingFromError) {
			return;
		}

		self::$count++;

		if(DevSetting::ERROR_SAVE_MAX !== NULL) {

			if(self::$count > DevSetting::ERROR_SAVE_MAX) {
				return;
			}

		}

		try {
			self::insert($eError, $cErrorTrace, $cErrorParameter);
		}
		catch(\Exception $e) {

			self::spool($eError, $cErrorTrace, $cErrorParameter);

			self::saveError(FALSE);
			self::handle($e);
			self::saveError(TRUE);

		}

	}

	private static function insert(Error $eError, \Collection $cErrorTrace, \Collection $cErrorParameter): void {

		Error::model()->insert($eError);

		if($cErrorTrace->notEmpty()) {
			ErrorTrace::model()->insert($cErrorTrace);
		}

		if($cErrorParameter->notEmpty()) {
			ErrorParameter::model()->insert($cErrorParameter);
		}

	}

	/**
	 * Keeps out of the database an error the database could not receive.
	 * During an outage every request fails the same way: one file per error and per minute.
	 */
	private static function spool(Error $eError, \Collection $cErrorTrace, \Collection $cErrorParameter): void {

		$eError['createdAt'] = \Clock::datetime();

		$file = self::getSpoolFile($eError);

		// Sur un disque plein, le gestionnaire d'erreurs se rappellerait lui-même
		self::$doNothingFromError = TRUE;

		try {

			if(is_dir(DevSetting::ERROR_SPOOL_DIRECTORY) === FALSE) {
				mkdir(DevSetting::ERROR_SPOOL_DIRECTORY, 0700);
			}

			if(
				file_exists($file) === FALSE and
				count(glob(DevSetting::ERROR_SPOOL_DIRECTORY.'/*')) < DevSetting::ERROR_SPOOL_MAX
			) {

				$content = serialize([$eError, $cErrorTrace, $cErrorParameter]);

				// Le cron ne lit jamais un fichier à moitié écrit : glob('*') ne liste pas un nom à point
				$fileWriting = DevSetting::ERROR_SPOOL_DIRECTORY.'/.'.basename($file).'-'.getmypid();

				if(file_put_contents($fileWriting, $content) === strlen($content)) {
					rename($fileWriting, $file);
				} else {
					unlink($fileWriting);
					error_log('devError not saved: '.$eError['message']);
				}

			}

		}
		finally {
			self::$doNothingFromError = FALSE;
		}

	}

	private static function getSpoolFile(Error $eError): string {

		$key = md5($eError['message'].'|'.$eError['file'].'|'.$eError['line']);

		return DevSetting::ERROR_SPOOL_DIRECTORY.'/'.\Clock::format('YmdHi').'-'.$key;

	}

	/**
	 * Saves the errors kept during an outage, under the date they happened.
	 */
	public static function replaySpool(): void {

		foreach(glob(DevSetting::ERROR_SPOOL_DIRECTORY.'/*') as $file) {

			// Un fichier refusé le serait chaque jour et arrêterait le cron : il s'abandonne, tracé dans le journal de PHP
			try {
				self::replaySpoolFile($file);
			}
			catch(\Throwable $e) {
				error_log('devError not replayed: '.basename($file).': '.self::getStoredMessage($e->getMessage()));
			}

			unlink($file);

		}

	}

	private static function replaySpoolFile(string $file): void {

		// replaySpool() trace déjà le fichier abandonné : l'avertissement de unserialize() ne dirait rien de plus
		self::$doNothingFromError = TRUE;

		$spooled = unserialize(file_get_contents($file), [
			'allowed_classes' => [Error::class, \Collection::class, \user\User::class]
		]);

		self::$doNothingFromError = FALSE;

		if($spooled === FALSE) {
			throw new \Exception('Unreadable file');
		}

		[$eError, $cErrorTrace, $cErrorParameter] = $spooled;

		// clean() efface tout ce qui précède par id la dernière ligne expirée : une ligne expirée à id élevé viderait le journal
		if($eError['createdAt'] < date('Y-m-d H:i:s', \Clock::shift('-'.DevSetting::ERROR_KEEP.' days'))) {
			return;
		}

		// Un insert interrompu par la panne a pu lui donner un id
		unset($eError['id']);

		self::insert($eError, $cErrorTrace, $cErrorParameter);

	}

	private static function handleDebug(Error $eError, \Collection $cErrorTrace, \Collection $cErrorParameter) {
		self::$count++;

		self::debug($eError, $cErrorTrace);

	}

	/**
	 * Write error text
	 *
	 * En HTTP, l'écho part dans le corps de la réponse : une réponse ajax cesse d'être du JSON, et
	 * ajax.js n'affiche plus aucune erreur de formulaire, seulement le panneau de développement. handle()
	 * ne passe pas ici en production, donc un formulaire muet en dev ne dit rien de la production.
	 */
	protected static function debug(Error $eError, \Collection $cErrorTrace) {

		self::$list[] = [$eError, $cErrorTrace];

		if(\Route::getRequestedWith() === 'cli') {
			echo self::debugCli($eError, $cErrorTrace);
		} else {
			echo self::debugHttp($eError, $cErrorTrace);
		}

	}

	public static function debugCli(Error $eError, \Collection $cErrorTrace): string {

		switch($eError['type']) {

			case Error::PHP :
				$title = $eError['code'];
				break;
			case Error::EXCEPTION :
				$title = 'PHP EXCEPTION';
				break;
			case Error::UNEXPECTED :
				$title = 'UNEXPECTED ACTION';
				break;
			case Error::INTEGRITY :
				$title = 'INTEGRITY ERROR';
				break;
		}

		$message = $eError['message'] ?: 'No message';

		$size = 100 - strlen($title) - 2;

		$h = "+".str_repeat('-', floor($size / 2))." ".$title." ".str_repeat('-', ceil($size / 2))."+\n";

		$h .= "  ".bold($message)."\n";

		if($eError['file'] and $eError['line']) {
			$h .= " ".str_repeat('-', 100)."\n";
			$h .= "  File: ".bold($eError['file'])." on line ".bold($eError['line'])."\n";
		}

		if($cErrorTrace->notEmpty()) {

			$h .= " ".str_repeat('-', 100)."\n";
			$h .= "  Stack trace:\n";
			$h .= str_replace("\n", "\n", rtrim(TraceLib::getCli($cErrorTrace)))."\n";

		}

		if($eError['data']) {
			$h .= " ".str_repeat('-', 100)."\n";
			foreach(self::flattenData($eError['data']) as $key => $value) {
				$h .= "  ".$key.": ".bold($value)."\n";
			}
		}

		$h .= "+".str_repeat('-', 100)."+\n";

		return $h;

	}

	public static function debugHttp(Error $eError, \Collection $cErrorTrace): string {

		if(\Route::getRequestedWith() === 'http') {

			\Asset::css('dev', 'dev.css');
			// Une erreur peut précéder le gabarit, et Asset sert les scripts dans l'ordre de leur première inscription.
			\Asset::js('util', 'lime.js');
			\Asset::js('dev', 'dev.js');

		}

		$h = '<div class="dev-error-php">'."\n";
		$h .= '<h2>';
		switch($eError['type']) {
			case Error::PHP :
				$h .= $eError['code'];
				break;
			case Error::EXCEPTION :
				$h .= $eError['class'];
				break;
		}
		$h .= '</h2>'."\n";

		$message = $eError['message'] ?: '<i>No message</i>';

		$h .= '<p>'.encode($message).'</p>'."\n";

		if($eError['file'] or $eError['line']) {
			$h .= '<div class="dev-error-php-place">File: <b>'.$eError['file'].'</b> on line <b>'.$eError['line'].'</b></div>'."\n";
		}

		if($cErrorTrace->notEmpty()) {
			$h .= '<h5>Stack trace:</h5>'."\n";
			$h .= TraceLib::getHttp($cErrorTrace);
		}

		if($eError['data']) {
			$h .= '<h5>Data:</h5>'."\n";
			$h .= self::getData($eError['data']);
		}

		$h .= '</div>'."\n";

		return $h;

	}

	public static function getData(array $data): string {

		$text = '<ul class="dev-error-trace">';

			foreach(self::flattenData($data) as $key => $value) {

				$text .= '<li>'.encode($key).': <b>'.encode($value).'</b></li>'."\n";

			}

		$text .= '</ul>';

		return $text;

	}

	/**
	 * Les données à plat, une ligne par valeur, chaque clé portant son chemin.
	 *
	 * Le rendu précédent ne lisait qu'un niveau et imprimait « array » pour le reste, ce qui masquait
	 * entièrement les données d'un contrôle d'intégrité, dont chaque anomalie est un tableau.
	 */
	public static function flattenData(array $data, string $prefix = ''): array {

		$lines = [];

		foreach($data as $key => $value) {

			$path = ($prefix === '') ? (string)$key : $prefix.'.'.$key;

			if(is_array($value)) {

				if($value === []) {
					$lines[$path] = '[]';
				} else {
					$lines += self::flattenData($value, $path);
				}

			} else {
				$lines[$path] = self::formatDataValue($value);
			}

		}

		return $lines;

	}

	protected static function formatDataValue(mixed $value): string {

		if($value === NULL) {
			return 'NULL';
		} else if($value === TRUE) {
			return 'TRUE';
		} else if($value === FALSE) {
			return 'FALSE';
		} else if(is_scalar($value)) {
			return (string)$value;
		} else if($value instanceof \Element) {
			return get_class($value).' #'.($value['id'] ?? '?');
		} else if(is_object($value)) {
			return get_class($value);
		} else {
			return gettype($value);
		}

	}

	protected static function buildTrace(Error $eError, array $trace): \Collection {

		switch($eError['class']) {

			case 'ElementException' :
				$trace = array_slice($trace, 1);
				break;

		}

		$cErrorTrace = new \Collection();

		foreach($trace as $value) {

			$arguments = self::buildArgs((array)($value['args'] ?? []));

			$cErrorTrace[] = [
				'error' => $eError,
				'file' => $value['file'] ?? NULL,
				'line' => $value['line'] ?? NULL,
				'function' => $value['function'] ?? NULL,
				'class' => $value['class'] ?? NULL,
				'arguments' => $arguments ? serialize($arguments) : NULL,
			];

		}

		return $cErrorTrace;

	}

	protected static function buildArgs(array $arguments): array {

		return array_map(self::describeArgument(...), $arguments);

	}

	/**
	 * What an argument was, never what it held.
	 *
	 * A trace is kept thirty days (`DevSetting::ERROR_KEEP`), read in clear in the administration
	 * screen and carried by every backup: a password or a token passed as an argument would sit
	 * there. Its type and its size answer what a diagnosis asks (which argument was null, empty, or
	 * a collection of zero) and cannot leak anything.
	 */
	private static function describeArgument(mixed $argument): string {

		if(is_object($argument)) {
			return get_class($argument);
		}

		if(is_array($argument)) {
			return 'array('.count($argument).')';
		}

		if(is_string($argument)) {
			return 'string('.strlen($argument).')';
		}

		return get_debug_type($argument);

	}

	protected static function buildParameter(Error $eError): \Collection {

		$cErrorParameter = new \Collection();

		$nameMax = ErrorParameter::model()->getPropertyRange('name')[1];

		foreach(['get' => $_GET, 'post' => $_POST, 'cookie' => $_COOKIE] as $type => $array) {

			foreach(self::scrub($array) as $key => $value) {

				$cErrorParameter[] = [
					'error' => $eError,
					'type' => $type,
					'name' => mb_substr(self::hideSecretShape((string)$key), 0, $nameMax),
					'value' => serialize(self::hideSecret($type, $key, $value)),
				];

			}

		}

		return $cErrorParameter;

	}

	/**
	 * Remplace par « ? » chaque octet hors UTF-8, noms de paramètres compris. Le visiteur écrit ce qu'il veut dans une
	 * adresse, et MySQL refuse la ligne entière pour un seul de ces octets, puis de nouveau quand le cron rejoue le
	 * fichier d'attente : l'erreur ne se lirait nulle part.
	 */
	private static function scrub(mixed $value): mixed {

		if(is_string($value)) {
			return mb_scrub($value);
		}

		if(is_array($value) === FALSE) {
			return $value;
		}

		$scrubbed = [];

		foreach($value as $key => $entry) {
			$scrubbed[self::scrub($key)] = self::scrub($entry);
		}

		return $scrubbed;

	}

	/**
	 * Replaces the value of a parameter that authenticates its bearer.
	 *
	 * Every cookie is hidden rather than a list of names: a diagnosis needs to know that a cookie
	 * was there, never what it held, and an authentication cookie added later is covered in advance.
	 * The value is replaced and not dropped, an absent parameter and an emptied one not telling the
	 * reader the same thing. Under any other name, the value only loses the keys it carries.
	 */
	public static function hideSecret(string $type, string $name, mixed $value): mixed {

		if($type === 'cookie' or self::isSecretName($name)) {
			return self::HIDDEN_VALUE;
		}

		return self::hideSecretShape($value);

	}

	/**
	 * Replaces each key told by its shape, in a text or in every text of an array, names included: an
	 * address may carry a token without a name (`?<token>`). What a signature signs stays readable,
	 * `shopSale:12:(hidden)` still telling which order failed.
	 */
	private static function hideSecretShape(mixed $value): mixed {

		if(is_string($value)) {
			return preg_replace(self::SECRET_SHAPE, self::HIDDEN_VALUE, $value);
		}

		if(is_array($value) === FALSE) {
			return $value;
		}

		$hidden = [];

		foreach($value as $key => $entry) {
			$hidden[self::hideSecretShape($key)] = self::hideSecretShape($entry);
		}

		return $hidden;

	}

	/**
	 * A name secret on every page, or declared by the page of this request. The parameters, the URLs and
	 * the JSON of a message read the same answer, one value being written in several of them.
	 */
	private static function isSecretName(string $name): bool {

		return (
			preg_match(self::SECRET_NAME, $name) === 1 or
			in_array($name, self::$hiddenNames, TRUE)
		);

	}

	/**
	 * Declares parameters whose value never reaches the error log, for the rest of the request.
	 *
	 * Called at the top of the page file, before `new Page`: the file is included before `Page::doRun()`
	 * plays the global constructors, which can already log the request (`PageLib::common()`) or raise,
	 * and that a call in the constructor of the page would come after. The names are also kept under the
	 * calling file, for `hideParametersOf()`.
	 */
	public static function hideParameter(string ...$names): void {

		$file = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'];

		self::$hiddenNamesByFile[$file] = array_values(array_unique([...(self::$hiddenNamesByFile[$file] ?? []), ...$names]));
		self::$hiddenNames = array_values(array_unique([...self::$hiddenNames, ...$names]));

	}

	/**
	 * Declares again the names `$file` declared when it was included, called by `Page::includeFile()` on
	 * each run of a page: after `resetHiddenParameters()`, a page already included in the process would
	 * otherwise run with its parameters in clear.
	 */
	public static function hideParametersOf(string $file): void {

		$names = self::$hiddenNamesByFile[realpath($file)] ?? [];

		self::$hiddenNames = array_values(array_unique([...self::$hiddenNames, ...$names]));

	}

	/**
	 * Forgets the names declared by `hideParameter()`. A request ends with its process under FPM,
	 * a command line runs several pages and tests in one.
	 */
	public static function resetHiddenParameters(): void {

		self::$hiddenNames = [];

	}

	/**
	 * The message as a log may keep it. The text tells a SQL error, not the class: `ModuleModel` throws a
	 * refused write again as a `ModuleException`, and a `catch` that calls `trigger_error()` keeps the
	 * text alone.
	 */
	private static function getStoredMessage(string $message): string {

		// En dev, l'erreur se lit à l'écran pour corriger : la base, la ligne ou la valeur refusée y restent en clair
		if(self::$mode === ENV_DEV or array_all(self::SQL_MARKS, fn(string $mark) => str_contains($message, $mark) === FALSE)) {
			return $message;
		}

		return self::hideSqlValues($message);

	}

	/**
	 * Replaces each value a failed SQL query quotes, and keeps its shape.
	 *
	 * The statement carries whatever was written, secrets, tokens and addresses included, and MySQL
	 * quotes values in its own message too (`Duplicate entry '…'`, `Incorrect string value: '…'`,
	 * `near '…'`). A name MySQL quotes after `key`, `column`, `field`, `table`, `constraint` or `in` stays
	 * readable, as does every number, the error being read to find the row and the column, never the value.
	 */
	public static function hideSqlValues(string $message): string {

		$hidden = "'".self::HIDDEN_VALUE."'";
		$literal = "'(?:[^'\\\\]++|\\\\.)*+";

		$position = strpos($message, self::SQL_STATEMENT);

		if($position === FALSE) {
			[$error, $statement] = [$message, ''];
		} else {
			[$error, $statement] = [substr($message, 0, $position), substr($message, $position)];
		}

		// What the caller wrote before the error is its own text, whose apostrophes quote nothing
		$start = 0;

		if(preg_match('/SQLSTATE\[|SQL error: /', $error, $match, PREG_OFFSET_CAPTURE) === 1) {
			$start = $match[0][1];
		}

		$caller = substr($error, 0, $start);
		$error = substr($error, $start);

		// MySQL quotes the value it refuses as it is, its own quotes unescaped: what it quotes before
		// a name, or before the line of a syntax error, is read up to that name or that line, and any
		// other value up to the last quote
		$error = preg_replace("/ near '.*' at line (\\d+)/s", ' near '.$hidden.' at line $1', $error);
		$error = preg_replace("/'.*?'(?= for (?:key|column) ')/s", $hidden, $error);
		$error = preg_replace("/ value: '(?!\\(hidden\\)')(?:.*'|.*\\z)/s", ' value: '.$hidden, $error);

		$error = preg_replace_callback("/".$literal."'/s", function(array $match) use ($error, $hidden): string {

			[$text, $offset] = $match[0];

			return (preg_match('/\\b(key|column|field|table|constraint|in) $/i', substr($error, 0, $offset)) === 1) ? $text : $hidden;

		}, $error, flags: PREG_OFFSET_CAPTURE);

		// A caller may have cut the statement inside a value: what follows its opening quote is hidden to the end
		return $caller.$error.preg_replace("/".$literal."(?:'|\\\\?\\z)/s", $hidden, $statement);

	}

	/**
	 * Replaces the value of each secret argument of the URLs a text carries, and each key told by its shape.
	 *
	 * A message quotes the URL that failed, signature included (`pdf.js` reports the page it could
	 * not load), and the request is a URL itself: hiding the GET parameters is not enough while
	 * their values are still written in clear in these two columns.
	 */
	public static function hideSecretInUrls(string $text): string {

		$text = preg_replace_callback('/([?&])([^=&?\s"\'<>]+)=([^&\s"\'<>#]*)/', function(array $match) {

			if(self::isSecretName($match[2])) {
				return $match[1].$match[2].'='.self::HIDDEN_VALUE;
			}

			return $match[0];

		}, $text);

		return self::hideSecretShape($text);

	}

	/**
	 * Replaces the value of each secret name of the JSON a message quotes: a connector reports the
	 * parameters it sent, and the code of an authorization is one of them. A caller may have cut the
	 * text inside a value, which is then hidden to the end. Only a simple value is hidden: a list, an
	 * object, a JSON escaped inside another one or a key written in escaped Unicode stays as is.
	 */
	public static function hideSecretInJson(string $text): string {

		return preg_replace_callback('/"([^"\\\\]++)"\s*+:\s*+(?:"(?:[^"\\\\]++|\\\\.)*+(?:"|\\\\?\z)|[^\s"{\[,}\]]++)/s', function(array $match) {

			if(self::isSecretName($match[1])) {
				return '"'.$match[1].'":"'.self::HIDDEN_VALUE.'"';
			}

			return $match[0];

		}, $text);

	}

	/**
	 * Override user
	 */
	public static function overrideUser(\user\User $eUser) {
		self::$overrideUser = $eUser;
	}

	/**
	 * Builds additional information for the devError
	 */
	protected static function buildMore(Error $eError) {

		// Get server name
		$eError['server'] = php_uname('n');

		// Get browser
		$eError['browser'] = \util\HttpLib::getBrowserString();

		// Get request
		$eError['request'] = SERVER('HTTP_HOST').LIME_REQUEST;

		// Get app
		$eError['app'] = last(\Lime::getApps());

		// Get version
		$eError['tag'] = exec('git rev-parse --abbrev-ref HEAD');
		$eError['modeVersion'] = \util\DeviceLib::version();

		// Le masque passe d'abord : il ne reconnait plus un nom dont un octet est remplacé, et il rallonge une valeur courte
		$eError['message'] = mb_scrub(self::hideSecretInJson(self::hideSecretInUrls(self::getStoredMessage($eError['message']))));
		$eError['request'] = mb_scrub(self::hideSecretInUrls($eError['request']));
		$eError['referer'] = mb_substr(mb_scrub(self::hideSecretInUrls(SERVER('HTTP_REFERER'))), 0, 255);

		if(self::$overrideUser !== NULL) {
			$eError['user'] = self::$overrideUser;
		} else {

			// Une reconnexion automatique lit la base : si elle ne répond pas, c'est peut-être l'erreur qu'on enregistre.
			// La colonne ne garde que l'id, et un fichier d'attente ne doit pas garder plus que la colonne.
			try {

				$eUser = \user\ConnectionLib::getOnline();

				if($eUser->notEmpty()) {
					$eError['user'] = new \user\User(['id' => $eUser['id']]);
				}

			}
			catch(\Exception) {
			}

		}

		$eError['data'] ??= [];

	}

	/**
	 * Display a 404 error
	 */
	public static function notFound(): string {

		$file = \Page::getOriginalPath();
		$target = first(\Page::getLastPages())[1];

		switch(\Route::getRequestedWith()) {

			case 'cli' :
				$methods = ['cli', 'cron', 'get', 'http'];
				break;

			default :
				$methods = [strtolower(\Route::getRequestMethod()), 'http'];
				break;

		}

		if(\Route::getRequestedWith() === 'cli') {
			return self::notFoundCli($file, $target, $methods);
		} else {
			return self::notFoundHttp($file, $target, $methods);
		}

	}

	protected static function notFoundHttp(string $file, string $target, array $methods): string {

		if(LIME_ENV !== ENV_DEV) {
			return '';
		}

		$exists = is_file($file);

		$h = '';

		$h .= '<div class="dev-error-php">';
		$h .= '<h2>404 Not Found</h2>';
		$h .= '<ul>
			<li>Access: <b>'.\Route::getRequestedWith().'</b></li>
			<li>Request: <b>'.LIME_REQUEST.'</b></li>
			<li>Request method: <b>'.\Route::getRequestMethod().'</b></li>
		</ul>';

		$h .= '<h4>File tested:</h4>';

		$label = $exists ? '<span class="label label-success"><b>found</b></span>' : '<span class="label label-danger"><b>not found</b></span>';

		$h .= '<ul>
			<li>'.$label.' <b>'.$file.'</b></li>
		</ul>';

		if($exists) {

			$h .= '<h4>Compatible declarations for HTTP:</h4>';
			$h .= '<ul>';

			foreach($methods as $method) {

				if($target === 'index') {
					$h .= '<li><span class="label label-danger"><b>not found</b></span> Page::<b>'.$method.'</b>(<i>callback</i>)</li>';
				} else {
					$h .= '<li><span class="label label-danger"><b>not found</b></span> Page::<b>'.$method.'</b>(\'<b>'.$target.'</b>\', <i>callback</i>)</li>';
				}

			}

			$h .= '</ul>';

		}

		$h .= '</div>';

		return $h;

	}

	protected static function notFoundCli(string $file, string $target, array $methods): string {

		$title = '404 Not Found';
		$exists = is_file($file);

		$size = 100 - strlen($title) - 2;

		$h = "+".str_repeat('-', floor($size / 2))." ".$title." ".str_repeat('-', ceil($size / 2))."+\n";

		$h .= "  Access: ".bold(\Route::getRequestedWith())."\n";
		$h .= "  Request: ".bold(LIME_REQUEST)."\n";
		$h .= "  Request method: ".bold(\Route::getRequestMethod())."\n";

		$h .= " ".str_repeat('-', 100)."\n";

		$h .= "  ";
		$h .= bold($exists ? '[found]' : '[not found]');
		$h .= " ".$file."\n";


		if($exists) {

			$h .= " ".str_repeat('-', 100)."\n";

			$h .= "  Compatible declarations for CLI:\n";

			foreach($methods as $method) {

				if($target === 'index') {
					$h .= '   * '.bold('[not found]').' Page::'.$method.'([callback])'."\n";
				} else {
					$h .= '   * '.bold('[not found]').' Page::'.$method.'(\''.$target.'\', [callback])'."\n";
				}

			}

		}

		$h .= "+".str_repeat('-', 100)."+\n";

		return $h;

	}

}
?>
