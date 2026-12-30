<?php
namespace dev;

/**
 * Une liste que l'on ordonne à la main se range par `\util\PositionLib`, qui prend le verrou de la liste avant de lire
 * ses rangs. Un rangement écrit à côté du trait oublie ce verrou sans que rien ne le dise, et deux gestes simultanés
 * laissent alors deux éléments au même rang (décidé le 2026-12-22).
 *
 * L'inventaire porte sur les méthodes des Lib qui portent un nom de rangement (`METHODS`). Celle qui n'appelle aucun
 * geste du trait se déclare dans `OUTSIDE`, avec ce qui l'en écarte.
 *
 * Un ajout ou une suppression écrit avant de rendre le verrou, sans exception. Un `commit()` placé avant
 * `parent::create()` laisserait un ajout simultané compter la liste sans l'élément, et prendre le même rang. Avant
 * `parent::delete()`, il laisserait à moitié faite une suppression interrompue ensuite. Le test d'un Lib ne le voit pas,
 * parce que la transaction du test tient le verrou jusqu'à sa fin et que ce `commit()` n'envoie rien.
 *
 * Ce qu'elle ne voit pas : un rangement écrit sous un autre nom, comme `PreferenceLib::updateShortcutPositions()`, et un
 * ajout ou une suppression qui ne prend pas le verrou, ou qui n'écrit pas par `parent::`.
 *
 * Lancement : dev/test package=dev file=PositionSentinel
 */
class PositionSentinelTest extends SentinelTest {

	/** Les noms que portent les rangements du dépôt. */
	const METHODS = ['updatePositions', 'updatePosition', 'incrementPosition', 'reorder'];

	/** Les gestes du trait qui écrivent les rangs d'une liste. */
	const GESTURES = ['writePositions', 'swapPosition', 'renumberPositions'];

	/** Les gestes du trait qui prennent le verrou d'une liste avant une écriture du Lib. */
	const LOCKS = ['getPositionNext', 'lockPositions'];

	/** Les écritures du Lib qui ajoutent un élément à la liste ou l'en retirent. */
	const WRITES = ['create', 'delete'];

	const BLOCK = 'les blocs d\'un objet forment un arbre, que `BlockLib::lockObject()` tient en entier, et chaque geste date l\'objet qui les porte';
	const SHARE = 'aucun index de `shopShare` ne commence par la boutique, et la lecture verrouillante du trait tiendrait les participations de toutes les autres';

	/**
	 * Les rangements écrits sans le trait, `'<fichier>:<méthode>' => '<raison>'`.
	 */
	const OUTSIDE = [
		'base/block/lib/Block.l.php:incrementPosition' => self::BLOCK,
		'base/block/lib/Block.l.php:updatePositions' => self::BLOCK,
		'base/dashboard/lib/Preference.l.php:updatePositions' => 'range des noms de pièces, dont une pièce jamais réglée n\'a pas de ligne, et écrit leur colonne et leur interrupteur avec leur rang',
		'base/product/lib/Variant.l.php:updatePositions' => 'écrit `variantPosition` et non `position`, le rang d\'une variante sous son produit principal',
		'commercialisation/shop/lib/Share.l.php:reorder' => self::SHARE,
		'commercialisation/shop/lib/Share.l.php:updatePositions' => self::SHARE,
		'community/forum/lib/Board.l.php:updatePositions' => 'range en un envoi les catégories et les salons de chacune, et un salon peut y changer de catégorie',
		'crop/sequence/lib/Flow.l.php:reorder' => 'compose les évènements d\'un itinéraire pour l\'écran, sans écrire de rang',
		'crop/sequence/lib/Flow.l.php:updatePosition' => 'une intervention porte jusqu\'à trois rangs, un par champ de semaine, et l\'envoi range des paires intervention et champ',
		'crop/series/lib/Task.l.php:updatePosition' => 'le trait n\'écrit que le rang, et ranger une intervention la date aussi (`updatedAt`), ce que l\'API lit pour rendre celles qui ont changé',
		'main/website/lib/Menu.l.php:updatePositions' => 'range un arbre à deux niveaux, dont le parent s\'écrit avec le rang',
		'production/map/lib/Plot.l.php:updatePositions' => 'admet une partie des jardins de la parcelle, celle que l\'écran laisse déplacer',
		'production/trial/lib/Criterion.l.php:updatePositions' => 'la note globale garde la tête de la liste, quelle que soit la place que l\'envoi lui donne',
		'production/trial/lib/Variety.l.php:updatePositions' => 'le refus porte sur l\'essai (`Trial::positions`) et non sur la variété',
	];

	/** Les verrous et les écritures lus, sans lesquels leur règle serait verte parce qu'elle ne lirait plus rien. */
	private array $read = [];

	public function init(): void {

		foreach($this->getPhpTokens([...self::METHODS, ...self::LOCKS], '.l.php') as $file => $tokens) {

			foreach(self::findOutside($tokens) as $method => $line) {
				$this->addFoundKey('outside', $file, $method, $line);
			}

			foreach(self::findWrites($tokens) as $method => [$lock, $write, $line]) {

				array_push($this->read, $lock, $write);

				if($line !== NULL) {
					$this->addFoundKey('released', $file, $method, $line);
				}

			}

		}

	}

	public function testPositionsGoThroughTheTrait(): void {

		$this->assertDeclared('outside', self::OUTSIDE, 'rangement d\'une liste écrit sans `\util\PositionLib` : prendre le trait dans le Lib et appeler `writePositions()`, `swapPosition()` ou `renumberPositions()`, ou déclarer la méthode avec ce que le trait ne sait pas faire pour elle');

	}

	public function testTheLockIsHeldUntilTheWrite(): void {

		$missing = array_diff([...self::LOCKS, ...self::WRITES], $this->read);

		$this->assertEquals([], $missing, 'verrou ou écriture que la règle ne lit plus dans aucun Lib : reporter dans `LOCKS` le nom que `\util\PositionLib` donne au geste qui prend le verrou : '.implode(', ', $missing));
		$this->assertDeclared('released', [], 'verrou de la liste rendu avant l\'écriture, si bien qu\'un geste simultané lirait la liste d\'avant : appeler `parent::create()` ou `parent::delete()` avant ce `commit()`, ou sortir par `return` après lui si c\'est un refus');

	}

	/** Chaque nom de rangement écrit sans le trait est trouvé à la ligne de son corps. */
	public function testDetectorFindsHandWrittenPositions(): void {

		$found = self::findOutside(SentinelLib::getTokens(<<<'PHP'
			<?php
			class ShelfLib extends ShelfCrud {
				public static function updatePositions(Room $eRoom, array $ids): void {
					foreach($ids as $position => $id) {
						Shelf::model()->whereId($id)->update(['position' => $position]);
					}
				}
				public static function updatePosition(Room $eRoom, array $ids): void {
					// self::writePositions(new Shelf(['room' => $eRoom]), $ids);
					self::update(new Shelf(), ['position']);
				}
				public static function incrementPosition(Shelf $e, int $increment): void {
					Shelf::model()->beginTransaction();
					Shelf::model()->commit();
				}
				private static function reorder(Room $eRoom): void {
					$renumberPositions = 1;
				}
			}
			PHP));

		$this->assertEquals(['updatePositions' => 3, 'updatePosition' => 8, 'incrementPosition' => 12, 'reorder' => 16], $found, 'un rangement écrit à la main sous chacun des quatre noms');

	}

	/** Un rangement qui passe par le trait, l'appel d'un rangement et une méthode d'un autre nom ne sont pas relevés. */
	public function testDetectorPassesTheTrait(): void {

		$found = self::findOutside(SentinelLib::getTokens(<<<'PHP'
			<?php
			class ShelfLib extends ShelfCrud {
				use \util\PositionLib;
				public static function updatePositions(Room $eRoom, array $ids): void {
					self::writePositions(new Shelf(['room' => $eRoom]), $ids);
				}
				public static function incrementPosition(Shelf $e, int $increment): void {
					static::swapPosition($e, $increment);
				}
				public static function delete(Shelf $e): void {
					Shelf::model()->beginTransaction();
					parent::delete($e);
					self::reorder($e['room']);
					Shelf::model()->commit();
				}
				public static function reorder(Room $eRoom): void {
					self::renumberPositions(new Shelf(['room' => $eRoom]));
				}
				public static function sortByName(\Collection $cShelf): void {
					$cShelf->sort('name');
				}
			}
			PHP));

		$this->assertEquals([], $found, 'aucun rangement écrit à la main dans un Lib qui prend le trait');

	}

	/** Un `commit()` que l'écriture suit est trouvé à sa ligne, seul, au fond d'un bloc ou devant une sortie qui n'est pas la sienne. */
	public function testDetectorFindsAReleasedLock(): void {

		$found = self::findWrites(SentinelLib::getTokens(<<<'PHP'
			<?php
			class ShelfLib extends ShelfCrud {
				public static function create(Shelf $e): void {
					Shelf::model()->beginTransaction();
					$e['position'] = self::getPositionNext($e);
					Shelf::model()->commit();
					parent::create($e);
				}
				public static function createCounted(Shelf $e): void {
					Shelf::model()->beginTransaction();
					static::lockPositions($e);
					if($e['shared']) {
						Shelf::model()->commit();
					}
					parent::create($e);
				}
				public static function merge(Shelf $e, Shelf $eShelfTarget): void {
					Shelf::model()->beginTransaction();
					self::lockPositions($e);
					Shelf::model()->commit();
					if($eShelfTarget->empty()) {
						return;
					}
					parent::delete($e);
				}
				public static function delete(Shelf $e): void {
					Shelf::model()->beginTransaction();
					self::lockPositions($e);
					Shelf::model()->commit();
					$e['room'] ?? throw new \Exception('Missing room');
					parent::delete($e);
				}
				public static function createPlayed(Shelf $e): void {
					Shelf::model()->playTransaction(function() use($e) {
						$e['position'] = self::getPositionNext($e);
					});
					parent::create($e);
				}
			}
			PHP));

		$this->assertEquals([
			'create' => ['getPositionNext', 'create', 6],
			'createCounted' => ['lockPositions', 'create', 13],
			'merge' => ['lockPositions', 'delete', 20],
			'delete' => ['lockPositions', 'delete', 29],
			'createPlayed' => ['getPositionNext', 'create', 34],
		], $found, 'un verrou rendu avant l\'écriture dans chacun des cinq gestes');

	}

	/**
	 * Un ajout et une suppression écrits sous le verrou sont lus sans être relevés, même quand un refus valide la
	 * transaction avant de sortir ou qu'une autre s'est close avant le verrou. Sans verrou ou sans `parent::`, rien n'est lu.
	 */
	public function testDetectorPassesALockHeldUntilTheWrite(): void {

		$found = self::findWrites(SentinelLib::getTokens(<<<'PHP'
			<?php
			class ShelfLib extends ShelfCrud {
				public static function create(Shelf $e): void {
					Shelf::model()->beginTransaction();
					$e['position'] = self::getPositionNext($e);
					if($e['position'] > Shelf::MAX) {
						Shelf::model()->commit();
						Shelf::fail('tooMany');
						return;
					}
					if($e['room']->empty()) {
						Shelf::model()->commit();
						throw new \NotExpectedAction('Missing room');
					}
					parent::create($e);
					Shelf::model()->commit();
				}
				public static function delete(Shelf $e): void {
					Room::model()->beginTransaction();
					RoomLib::open($e['room']);
					Room::model()->commit();
					Shelf::model()->beginTransaction();
					self::lockPositions($e);
					parent::delete($e);
					Shelf::model()->commit();
				}
				public static function createFirst(Shelf $e): void {
					Shelf::model()->beginTransaction();
					Shelf::model()->commit();
					parent::create($e);
				}
				public static function createPlayed(Shelf $e): void {
					Shelf::model()->playTransaction(function() use($e) {
						$e['position'] = self::getPositionNext($e);
						parent::create($e);
					});
				}
				public static function split(Payment $e): void {
					$e['position'] = self::getPositionNext($e['subscription']);
					Payment::model()->commit();
					self::create($e);
				}
				private static function getPositionNext(Subscription $eSubscription): int {
					return 1;
				}
			}
			PHP));

		$this->assertEquals([
			'create' => ['getPositionNext', 'create', NULL],
			'delete' => ['lockPositions', 'delete', NULL],
			'createPlayed' => ['getPositionNext', 'create', NULL],
		], $found, 'trois gestes lus, aucun ne rend le verrou avant l\'écriture');

	}

	/**
	 * Les rangements qui n'appellent aucun geste du trait, par le nom de la méthode, avec la ligne de leur corps.
	 *
	 * @return array<string, int>
	 */
	private static function findOutside(array $tokens): array {

		$found = [];

		foreach(self::getFunctions($tokens) as [$opening, $closing]) {

			$method = self::getFunctionName($tokens, $opening);

			if(in_array($method, self::METHODS, TRUE) and self::callsTrait($tokens, $opening, $closing) === FALSE) {
				$found[$method] = $tokens[$opening][2];
			}

		}

		return $found;

	}

	private static function callsTrait(array $tokens, int $opening, int $closing): bool {

		for($i = $opening; $i < $closing; $i++) {

			if($tokens[$i][0] === T_DOUBLE_COLON and in_array($tokens[$i + 1][1], self::GESTURES, TRUE)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Les méthodes qui prennent le verrou de la liste (`LOCKS`) puis écrivent par `parent::` (`WRITES`), avec le geste du
	 * verrou, l'écriture et la ligne du `commit()` qui le rend entre les deux, NULL quand il tient jusqu'à l'écriture. Un
	 * `playTransaction()` rend le verrou pris dans son geste à la fin de l'appel.
	 *
	 * L'écriture suit un `commit()`, même depuis un bloc refermé, sauf quand le bloc de ce `commit()` finit par `return` ou
	 * `throw`, la forme d'un refus.
	 *
	 * @return array<string, array{string, string, ?int}>
	 */
	private static function findWrites(array $tokens): array {

		$found = [];

		foreach(self::getFunctions($tokens) as [$opening, $closing]) {

			$lock = NULL;
			$depth = 0;

			// La ligne du premier `commit()` de chaque bloc encore ouvert, par la profondeur du bloc
			$commits = [];

			// La ligne de chaque `playTransaction()`, par la position où son appel se ferme
			$plays = [];

			for($i = $opening; $i < $closing; $i++) {

				$type = $tokens[$i][0];
				$called = $tokens[$i + 1][1];

				if($type === '{' or $type === T_CURLY_OPEN or $type === T_DOLLAR_OPEN_CURLY_BRACES) {
					$depth++;
				} else if($type === '}') {

					if(isset($commits[$depth])) {
						$commits[$depth - 1] ??= $commits[$depth];
						unset($commits[$depth]);
					}

					$depth--;

				} else if(($type === T_RETURN or $type === T_THROW) and in_array($tokens[$i - 1][0], ['{', '}', ';'], TRUE)) {
					// Un `throw` au milieu d'une instruction, après `??` par exemple, ne ferme pas son bloc
					unset($commits[$depth]);
				} else if($type === T_OBJECT_OPERATOR and $called === 'commit') {
					$commits[$depth] ??= $tokens[$i][2];
				} else if($type === T_OBJECT_OPERATOR and $called === 'playTransaction') {
					$plays[SentinelLib::getClosing($tokens, $i + 2)] = $tokens[$i][2];
				} else if(isset($plays[$i])) {
					$commits[$depth] ??= $plays[$i];
				} else if($type === T_DOUBLE_COLON and in_array($called, self::LOCKS, TRUE)) {
					// Le verrou se prend ici, et un `commit()` d'avant ne le rend pas
					$commits = [];
					$lock = $called;
				} else if($lock !== NULL and $type === T_DOUBLE_COLON and in_array($called, self::WRITES, TRUE) and $tokens[$i - 1][1] === 'parent') {
					$found[self::getFunctionName($tokens, $opening)] = [$lock, $called, ($commits === []) ? NULL : min($commits)];
					break;
				}

			}

		}

		return $found;

	}

}
