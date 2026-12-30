<?php
/**
 * `NotifiableTest` émet depuis les classes de `notifiableEmitter`, et celles de `notifiableObserver` lui répondent.
 * Aucun des deux n'est un package du dépôt, le test inscrit l'observateur le temps de son cas. Ce fichier est chargé
 * par `require_once` depuis `Notifiable.t.php`, le lanceur ne prenant que les `.t.php`.
 */
namespace {

	/** Sans espace de noms, comme `Route`. */
	class NotifiableEmitter {

		use Notifiable;

		public static function emit(string $event, ...$data): array {
			return self::notify($event, ...$data);
		}

	}

	/** Sans espace de noms, comme les gabarits des sites. */
	class NotifiableTemplate {

		use Notifiable;

		public static function emit(string $event, ...$data): array {
			return self::notify($event, ...$data);
		}

	}

}

namespace notifiableEmitter {

	class EmitterLib {

		use \Notifiable;

		public static function emit(string $event, ...$data): array {
			return self::notify($event, ...$data);
		}

		public static function collect(string $event): array {

			$values = [];

			self::notify($event, $values);

			return $values;

		}

		public static function getService(string $event): array {
			return self::notifyService($event, ['read', 'write']);
		}

		public static function getProvider(string $event): array {
			return self::notifyProvider($event, CardProviderLib::class);
		}

	}

	class EmitterUi {

		use \Notifiable;

		public static function emit(string $event, ...$data): array {
			return self::notify($event, ...$data);
		}

	}

	abstract class CardProviderLib {

	}

}

namespace notifiableObserver {

	class NotifiableEmitterObserverLib {

		public static int $stops = 0;

		public static function getNames(...$data): array {
			return ['lib', ...$data];
		}

		public static function fillValues(array &$values): void {
			$values[] = 'lib';
		}

		public static function getStop(): never {

			self::$stops++;

			throw new \ObserverOutput(['stop']);

		}

		public static function getReader(): array {
			return ['read' => fn() => 'read', 'write' => fn() => 'write'];
		}

		public static function getCard(): string {
			return CardLib::class;
		}

	}

	class NotifiableEmitterObserverUi {

		public static function getNames(...$data): array {
			return ['ui', ...$data];
		}

	}

	class LimeObserverLib {

		public static function getNames(...$data): array {
			return ['lime', ...$data];
		}

	}

	class NotifiableOtherObserverLib {

		public static function getNames(...$data): array {
			return ['other', ...$data];
		}

		public static function getReader(): array {
			return ['read' => fn() => 'other', 'write' => fn() => 'other'];
		}

		public static function getCard(): string {
			return CardLib::class;
		}

	}

	class CardLib extends \notifiableEmitter\CardProviderLib {

	}

	/** Hérite d'un émetteur d'un autre package. */
	class EmitterChildLib extends \notifiableEmitter\EmitterLib {

	}

}
?>
