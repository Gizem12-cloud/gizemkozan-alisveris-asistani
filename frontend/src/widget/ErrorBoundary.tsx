import { Component, type ReactNode } from 'react';
import { clearSession } from './storage';

type Props = {
  children: ReactNode;
};

type State = {
  failed: boolean;
};

// Widget çizilirken hata verirse hiçbir şey göstermez; mağaza sayfası etkilenmez. Sohbet kaydı da silinir:
// bozuk bir kayıt her sayfa yüklemesinde widget'ı tekrar çökertmesin. (Uyarı createRoot'un onCaughtError'unda.)
// Tıklama ve async hataları buraya gelmez; onlar handleSend'in try/catch'inde.
class ErrorBoundary extends Component<Props, State> {
  state: State = { failed: false };

  static getDerivedStateFromError(): State {
    return { failed: true };
  }

  componentDidCatch() {
    clearSession();
  }

  render() {
    return this.state.failed ? null : this.props.children;
  }
}

export default ErrorBoundary;
