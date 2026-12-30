<?php
namespace structure;

/**
 * Le compte sous lequel agit une clé d'API pendant les tests, remis avant chaque fichier par `main/Lime.s.php`.
 *
 * Le dépôt de l'équipe le déclare dans `UserSetting::$apiUserId`, marqué `#[\ClosedSource]`, et la copie publique
 * reçoit cette déclaration vide : ses tests agissent alors sous le compte d'API du décor, retrouvé par son
 * adresse. Une base de dev qui n'est pas une copie de la production n'a pas le compte déclaré : ses tests prennent
 * aussi celui du décor, sans quoi chaque écriture de l'API lèverait sur un auteur vide. La valeur fermée ne se
 * reconstitue pas.
 *
 * Sans base joignable, la déclaration reste telle quelle : une sentinelle ne lit que les sources, et une machine
 * d'essai les joue sans MySQL. Un test qui lit la base lève de lui-même à sa première requête.
 *
 * L'affectation vit sous `test/`, comme celle d'`ApiKeyRight.t.php` : hors d'un test, une valeur marquée ne se
 * réaffecte pas (`PublicDataSentinel::testClosedSourceMarked()`), et le produit d'une installation publique garde
 * la déclaration vide. Hors d'un `.t.php`, que le lanceur instancierait, le fichier se charge par `require_once`.
 */
class ApiUserFixture {

	public static function reset(?int $declared): void {

		try {
			$exists = ($declared !== NULL and \user\User::model()->whereId($declared)->exists());
			$apiUserId = $exists ? $declared : FixtureLib::getApiUserId();
		}
		catch(\ConnectionDatabaseException) {
			$apiUserId = $declared;
		}

		\user\UserSetting::$apiUserId = $apiUserId;

	}

}
?>
