// Sayfa yenileme ve mağazanın kendi sayfasına geçiş (testlerde sahtesi konur).

export const navigation = {
  reload(): void {
    window.location.reload();
  },
  // Sadece aynı mağazanın yolu ("/order") ya da sayfa içi bağlantı ("#siparis").
  go(path: string): void {
    if (path.startsWith('#')) {
      window.location.hash = path;
      return;
    }
    if (path.startsWith('/') && !path.startsWith('//')) window.location.assign(path);
  },
};
