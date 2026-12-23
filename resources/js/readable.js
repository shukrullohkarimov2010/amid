/**
 * Браузер и сервер сообщают об ошибках и по-английски («Failed to fetch», «CSRF token mismatch.», «Server Error»).
 * Человеку показывается только русский текст; иначе — замена, объясняющая, что сделать.
 */
export const NO_LINK = 'Нет связи с сервером. Проверьте подключение и повторите.';

export const readableText = (text, fallback = NO_LINK) => (/[а-яё]/i.test(String(text ?? '')) ? String(text) : fallback);
