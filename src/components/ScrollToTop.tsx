import { useLayoutEffect } from 'react';
import { useLocation } from 'react-router';

const ScrollToTop = () => {
  const { pathname } = useLocation();

  useLayoutEffect(() => {
    // Older editor DOM libraries may not declare the optional Navigation API.
    const navigation = (window as Window & { navigation?: EventTarget }).navigation;
    if (!navigation) return;

    // Own the initial load, then preserve native Back/Forward restoration.
    const restoreHistoryScroll = () => {
      window.history.scrollRestoration = 'auto';
    };
    window.history.scrollRestoration = 'manual';
    navigation.addEventListener('navigate', restoreHistoryScroll);
    return () => {
      navigation.removeEventListener('navigate', restoreHistoryScroll);
      restoreHistoryScroll();
    };
  }, []);

  useLayoutEffect(() => {
    window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
  }, [pathname]);

  return null;
};

export default ScrollToTop;
