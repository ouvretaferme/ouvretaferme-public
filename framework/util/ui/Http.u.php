<?php
namespace util;

/**
 * Http
 */
class HttpUi {

	/**
	 * Remove an argument from a query string
	 *
	 * @param string $request
	 * @param string|array $arguments
	 * @return string
	 */
	public static function removeArgument(string $request, string $argument): string {

		return self::replaceArgument($request, $argument, NULL);

	}

	/**
	 * Set an argument from a query string (replace the existing one)
	 *
	 * @param string $request
	 * @param string $argument
	 * @param string $value
	 * @param bool $encode
	 * @return string
	 */
	public static function setArgument(string $request, string $argument, $value = NULL, bool $encode = TRUE): string {

		if($value === NULL) {
			return self::replaceArgument($request, $argument, $argument);
		}

		return self::replaceArgument($request, $argument, $argument.'='.($encode ? rawurlencode($value) : $value));

	}

	/**
	 * Remplace un argument de l'adresse, ou le retire quand `$replacement` est NULL. L'ancre reste à la fin, comme dans
	 * `String.prototype.replaceArgument()` de `lime.js`.
	 */
	private static function replaceArgument(string $request, string $argument, ?string $replacement): string {

		preg_match('/^([^?#]*)\??([^#]*)(.*)$/s', $request, $match);
		[, $path, $query, $anchor] = $match;

		$names = [$argument, rawurlencode($argument)];
		$list = [];

		foreach(array_filter(explode('&', $query), fn(string $current) => $current !== '') as $current) {

			if(in_array(explode('=', $current, 2)[0], $names, TRUE) === FALSE) {
				$list[] = $current;
			} else if($replacement !== NULL) {
				$list[] = $replacement;
				$replacement = NULL;
			}

		}

		if($replacement !== NULL) {
			$list[] = $replacement;
		}

		return $path.($list ? '?'.implode('&', $list) : '').$anchor;

	}

}
?>
