<?php
namespace api;

/**
 * Le canal des écrans qui relisent : un écran ouvert sur un sujet (une ressource et un élément d'une structure)
 * demande à intervalle court le dernier événement de ce sujet, et ne relit son état que quand il a changé. Aucune
 * connexion n'est tenue, chaque relecture est une requête comme les autres (décidé le 2026-12-17).
 *
 * Les événements s'écrivent dans la table des webhooks, sans envoi : aucun lecteur des envois ne les voit. Ils ne
 * s'écrivent que pour une structure qu'un écran écoute (`listen()`), et la purge des webhooks les emporte avec les
 * autres. Un type du canal est déclaré par un observateur `getLiveTypes`, à part du catalogue des webhooks : il ne
 * se souscrit pas par webhook, et ne porte donc aucune promesse envers un client de l'API.
 *
 * Coupé par `ApiSetting::IS_LIVE_ACTIVE` : plus rien ne s'écoute ni ne s'écrit.
 */
class LiveLib {

	use \Notifiable;

	private static array $types = [];
	private static ?array $catalog = NULL;

	// Redis injoignable déjà dit au journal depuis sa dernière réponse : une relecture le touche jusqu'à trois fois, à
	// chaque relecture de chaque écran, et un avertissement par panne suffit. Chaque réponse de Redis le lève, pour qu'un
	// processus long (file, tâche planifiée) dise aussi la panne suivante
	private static bool $cacheWarned = FALSE;

	/**
	 * La porte par laquelle un test déclare ses types, à côté des observateurs `getLiveTypes`, dans la même forme
	 * `[type => ressource]`. La mémoire du catalogue repart de zéro : un type déclaré après la première lecture y entre.
	 */
	public static function autoload(\Closure $types): void {

		self::$types[] = $types;
		self::$catalog = NULL;

	}

	/**
	 * Le catalogue du canal : pour chaque type, la ressource que son événement désigne, sous le nom de sa route de
	 * lecture. Qu'une ressource déclarée ait une route de lecture est tenu par un test (`LiveTest::testCatalogIsReadable()`).
	 *
	 * Les mêmes refus que `WebhookLib::getTypes()`, `emit()` écrivant comme lui sans `build()`, et un de plus : un type
	 * déjà au catalogue des webhooks, qu'un même nom ferait lire de deux façons.
	 *
	 * @return array<string, string>
	 */
	public static function getTypes(): array {

		if(self::$catalog !== NULL) {
			return self::$catalog;
		}

		[, $lengthType] = WebhookEvent::model()->getPropertyRange('type');
		[, $lengthResource] = WebhookEvent::model()->getPropertyRange('resource');

		$typesWebhook = WebhookLib::getTypes();

		// Publié seulement entier : un refus laisserait sinon une carte partielle, que les lectures
		// suivantes prendraient pour le catalogue.
		$catalog = [];

		$declarations = self::notify('getLiveTypes');

		foreach(self::$types as $types) {
			$declarations[] = $types();
		}

		foreach($declarations as $declaration) {

			foreach($declaration as $type => $resource) {

				if(array_key_exists($type, $catalog)) {
					throw new \Exception('Live type '.$type.' is declared twice');
				}

				if(array_key_exists($type, $typesWebhook)) {
					throw new \Exception('Live type '.$type.' is already a webhook type');
				}

				if(mb_strlen($type) > $lengthType) {
					throw new \Exception('Live type '.$type.' exceeds '.$lengthType.' characters, the size of the column that stores it');
				}

				if(mb_strlen($resource) > $lengthResource) {
					throw new \Exception('Resource '.$resource.' of live type '.$type.' exceeds '.$lengthResource.' characters, the size of the column that stores it');
				}

				$catalog[$type] = $resource;

			}

		}

		self::$catalog = $catalog;

		return self::$catalog;

	}

	/**
	 * Un écran de la structure écoute pendant `$seconds` secondes : ses événements s'écrivent jusque-là. La durée
	 * vient du package, qui sait à quel intervalle ses écrans relisent. Sans Redis, rien ne s'écoute et le journal
	 * le dit : l'écran relit alors un sujet qui n'avance pas, comme sur un canal coupé.
	 */
	public static function listen(int $reference, int $seconds): void {

		if(ApiSetting::isLiveActive() === FALSE) {
			return;
		}

		try {
			\Cache::redis()->set(self::getListenKey($reference), 1, $seconds);
			self::$cacheWarned = FALSE;
		} catch(\Throwable $throwable) {
			self::warnCache('Live channel of reference '.$reference.' could not be listened to', $throwable);
		}

	}

	/**
	 * Enregistre qu'un élément vient de changer, si un écran de sa structure écoute. L'écriture attend la validation
	 * de la transaction du geste (`ModuleModel::afterCommit()`), sous la clé du sujet : un geste qui touche trois fois
	 * le même sujet n'écrit qu'une ligne, un geste annulé n'en écrit aucune, et la ligne écrite hors du geste ne
	 * retient aucun verrou que deux gestes concurrents se disputeraient.
	 *
	 * Un type hors du catalogue, ou une ressource qui n'est pas celle de son type, lève et fait échouer le geste : le
	 * couple est écrit en dur chez l'appelant. Toute autre levée part au journal, sans écrire.
	 */
	public static function emit(int $reference, string $type, string $resource, int $element): void {

		$types = self::getTypes();

		if(array_key_exists($type, $types) === FALSE) {
			throw new \Exception('Live type '.$type.' is not declared');
		}

		if($types[$type] !== $resource) {
			throw new \Exception('Live type '.$type.' sends resource '.$types[$type].', not '.$resource);
		}

		if(ApiSetting::isLiveActive() === FALSE) {
			return;
		}

		try {
			$listened = \Cache::redis()->exists(self::getListenKey($reference));
			self::$cacheWarned = FALSE;
		} catch(\Throwable $throwable) {
			self::warnCache('Live event '.$type.' of reference '.$reference.' could not be recorded', $throwable);
			return;
		}

		if($listened === FALSE) {
			return;
		}

		WebhookEvent::model()->afterCommit('api-live-'.$reference.'-'.$resource.'-'.$element, function() use($reference, $type, $resource, $element): void {

			// La transaction du geste est validée quand ce rappel tourne : une levée ferait échouer un geste enregistré
			// (`ModuleModel::afterCommit()`), elle part donc au journal
			try {

				$eWebhookEvent = new WebhookEvent([
					'reference' => $reference,
					'type' => $type,
					'resource' => $resource,
					'element' => $element
				]);

				// Sans build(), comme WebhookEventLib::emitByElements() : le type et la ressource viennent du catalogue,
				// dont getTypes() a jugé les longueurs, et les deux ids de l'appelant
				WebhookEventLib::create($eWebhookEvent);

				\Cache::redis()->set(self::getLastKey($reference, $resource, $element), $eWebhookEvent['id'], ApiSetting::LIVE_WITNESS_SECONDS);

			} catch(\Throwable $throwable) {
				trigger_error('Live event '.$type.' of reference '.$reference.' could not be recorded: '.get_class($throwable).' '.$throwable->getMessage(), E_USER_WARNING);
			}

		});

	}

	/**
	 * L'id du dernier événement d'un sujet, 0 sans événement : un écran relit son état quand il diffère de celui qu'il
	 * a vu.
	 *
	 * ⚠️ La valeur n'est pas monotone : l'appelant compare par différence, jamais par « plus grand ». Elle recule quand
	 * la purge emporte les événements après `ApiSetting::WEBHOOK_RETENTION_DAYS` jours, quand deux gestes concurrents
	 * posent le témoin dans le désordre, et quand le témoin expire et se relit en base, où un événement de webhook du
	 * même sujet compte aussi. Dans chaque cas, l'écran relit une fois de trop, jamais une fois de moins.
	 *
	 * Le témoin absent (Redis vidé, clé expirée), le dernier id se lit en base, une descente dans l'index (`reference`,
	 * `resource`, `element`), et le témoin se repose. Sans Redis, la base répond à chaque appel.
	 */
	public static function getLast(int $reference, string $resource, int $element): int {

		$key = self::getLastKey($reference, $resource, $element);

		try {

			$last = \Cache::redis()->get($key);
			self::$cacheWarned = FALSE;

			if($last !== FALSE) {
				return (int)$last;
			}

		} catch(\Throwable $throwable) {
			self::warnCache('Live witness of reference '.$reference.' could not be read', $throwable);
		}

		// MAX() rend NULL sur un sujet sans événement
		$last = WebhookEvent::model()
			->whereReference($reference)
			->whereResource($resource)
			->whereElement($element)
			->getValue(new \Sql('MAX(id)', 'int')) ?? 0;

		try {
			\Cache::redis()->set($key, $last, ApiSetting::LIVE_WITNESS_SECONDS);
			self::$cacheWarned = FALSE;
		} catch(\Throwable $throwable) {
			self::warnCache('Live witness of reference '.$reference.' could not be written', $throwable);
		}

		return $last;

	}

	/** Le journal, jamais une levée : sans Redis, le geste passe et l'écran relit un sujet qui n'avance pas. */
	private static function warnCache(string $message, \Throwable $throwable): void {

		if(self::$cacheWarned) {
			return;
		}

		self::$cacheWarned = TRUE;

		trigger_error($message.': '.get_class($throwable).' '.$throwable->getMessage(), E_USER_WARNING);

	}

	public static function getListenKey(int $reference): string {
		return 'api-live-listen-'.$reference;
	}

	public static function getLastKey(int $reference, string $resource, int $element): string {
		return 'api-live-last-'.$reference.'-'.$resource.'-'.$element;
	}

}
?>
