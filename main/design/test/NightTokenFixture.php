<?php
namespace design;

/**
 * Les jetons d'une page d'administration, lus dans ses feuilles : ceux de `:root`, puis ceux qu'`admin.css` pose sur le body, et
 * `admin-night.css` après elle quand l'appareil est réglé sur le sombre.
 *
 * Une variable se calcule là où elle est déclarée : un jeton de `:root` qui en cite un autre garde la valeur que cet autre a sur
 * `:root`, même quand le body la change. `getValue()` suit cette règle.
 */
class NightTokenFixture {

	const ADMIN = 'main/main/static/css/admin.css';
	const NIGHT = 'main/main/static/css/admin-night.css';

	/** La requête sous laquelle une feuille écrit la nuit : l'écran seul, le papier reste de jour. */
	const MEDIA = '@media screen and (prefers-color-scheme: dark)';

	/** Les feuilles que toute page d'administration charge et qui posent des jetons sur `:root`, dans leur ordre. */
	const ROOT = [
		'framework/util/static/css/lime.css',
		'main/main/static/css/reboot.css',
		'main/main/static/css/component.css',
		'main/main/static/css/juiciness.css',
		'main/main/static/css/root.css',
		'main/main/static/css/template-base.css',
		'framework/util/static/css/form.css',
	];

	/**
	 * @return array<string, array{value: string, file: string, line: int}>
	 */
	public static function getRootTokens(): array {

		$tokens = [];

		foreach(self::ROOT as $file) {
			$tokens = self::readTokens($file, ':root') + $tokens;
		}

		return $tokens;

	}

	/**
	 * Les jetons du body, de jour, ou la nuit.
	 *
	 * @return array<string, array{value: string, file: string, line: int}>
	 */
	public static function getBodyTokens(bool $night): array {
		return ($night ? self::getNightTokens() : []) + self::readTokens(self::ADMIN, 'body[data-template~="admin"]');
	}

	/**
	 * @return array<string, array{value: string, file: string, line: int}>
	 */
	public static function getNightTokens(): array {
		return self::readTokens(self::NIGHT, 'body[data-template~="night"]', self::MEDIA);
	}

	/**
	 * La valeur d'un jeton sur le body, une fois suivis les `var()` qui ne font que renvoyer à un autre, ou NULL s'il n'existe
	 * pas. Un mélange se rend tel qu'il est écrit. `$root` vient de `getRootTokens()` et `$body` de `getBodyTokens()`.
	 */
	public static function getValue(string $name, array $root, array $body): ?string {

		while(TRUE) {

			if(array_key_exists($name, $body)) {
				$value = $body[$name]['value'];
			} else if(array_key_exists($name, $root)) {
				$value = $root[$name]['value'];
				$body = [];
			} else {
				return NULL;
			}

			if(preg_match('/^var\((--[\w-]+)\)$/', $value, $match) === 0) {
				return $value;
			}

			$name = $match[1];

		}

	}

	/**
	 * Les jetons qu'une feuille pose sur ce sélecteur, sous cette règle `@` et pas une autre.
	 *
	 * @return array<string, array{value: string, file: string, line: int}>
	 */
	public static function readTokens(string $file, string $selector, string $media = ''): array {

		$tokens = [];

		foreach(\dev\CssLib::parseRules(file_get_contents(\dev\SentinelLib::getRoot().'/'.$file)) as $rule) {

			if(
				$rule['media'] !== $media or
				in_array($selector, $rule['selectors'], TRUE) === FALSE
			) {
				continue;
			}

			foreach($rule['declarations'] as [$property, $value, $line]) {

				if(str_starts_with($property, '--')) {
					$tokens[$property] = ['value' => $value, 'file' => $file, 'line' => $line];
				}

			}

		}

		return $tokens;

	}

}
?>
