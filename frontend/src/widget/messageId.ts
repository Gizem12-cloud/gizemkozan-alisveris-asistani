// Mesajın kalıcı kimliği: liste anahtarı (React key) ve akış kartının hedeflenmesi için. Sıra numarası değil —
// karşılama başa eklenince ya da liste kısalınca kayan indeks yanlış mesajı güncellemesin.

let counter = 0;

export function newMessageId(): string {
  counter += 1;
  return `m-${Date.now().toString(36)}-${counter.toString(36)}`;
}

const ID_PATTERN = /^[A-Za-z0-9_-]{1,40}$/;

export function isMessageId(value: unknown): value is string {
  return typeof value === 'string' && ID_PATTERN.test(value);
}
