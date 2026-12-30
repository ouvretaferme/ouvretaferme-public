<?php
namespace editor;

/**
 * Une valeur de texte enrichi ne fait ouvrir aucun fichier ni aucune adresse par une entité externe.
 *
 * Le parseur XML recevait les constantes `LIBXML_HTML_*`, qui sont celles du parseur HTML : passées à
 * `loadXml()`, elles valent d'autres options, `LIBXML_NOXMLDECL` la substitution des entités
 * (`LIBXML_NOENT`) et `LIBXML_HTML_NODEFDTD` le chargement d'une DTD externe (`LIBXML_DTDLOAD`). Une
 * entité `SYSTEM` était donc lue au chargement, fichier du serveur ou adresse du réseau interne, même
 * si le rendu levait ensuite sur le DOCTYPE. Une valeur écrite par `build()` passe d'abord par
 * `XmlLib::fromHtml()`, qui ne garde aucun DOCTYPE : le test donne la valeur brute, celle qu'un chemin
 * d'écriture hors de `build()` laisserait passer, et compte les ouvertures par un flux à lui.
 *
 * Lancement : dev/test package=editor file=XmlEntity
 */
class XmlEntityTest extends \Test {

	public function testAnExternalEntityIsNeverOpened(): void {

		XmlEntityStream::$opened = [];
		stream_wrapper_register('xmlentitytest', XmlEntityStream::class);

		try {

			foreach([
				'lecture' => fn(string $value) => new EditorUi()->value($value),
				'éditeur' => fn(string $value) => new EditorFormatterUi()->getFromXml($value),
				'images' => fn(string $value) => new XmlLib()->extractImages($value)
			] as $path => $read) {

				$value = '<!DOCTYPE main SYSTEM "xmlentitytest://dtd-'.$path.'" [<!ENTITY e SYSTEM "xmlentitytest://entite-'.$path.'">]><main><p>Avant &e; après</p></main>';

				try {
					$read($value);
				} catch(\Throwable) {
					// Le rendu peut lever sur le DOCTYPE : ce qui compte est ce que le chargement a ouvert avant
				}

			}

		} finally {
			stream_wrapper_unregister('xmlentitytest');
		}

		$this->assertEquals([], XmlEntityStream::$opened, 'aucune entité ni DTD externe n\'est ouverte : '.implode(', ', XmlEntityStream::$opened));

	}

}

/**
 * Le flux qui note ce que libxml ouvre, et ne rend rien.
 */
class XmlEntityStream {

	public static array $opened = [];

	public mixed $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		self::$opened[] = $path;
		return TRUE;
	}

	public function stream_read(int $count): string|false {
		return '';
	}

	public function stream_eof(): bool {
		return TRUE;
	}

	public function stream_stat(): array|false {
		return [];
	}

	public function url_stat(string $path, int $flags): array|false {
		self::$opened[] = $path;
		return ['size' => 0];
	}

	public function stream_close(): void {
	}

}
?>
