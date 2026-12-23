// Test environment setup

// jsdom lacks ResizeObserver, which antd/rc-component observe on mount.
/* eslint-disable class-methods-use-this -- no-op stub methods */
class ResizeObserverStub {
  observe(): void {}

  unobserve(): void {}

  disconnect(): void {}
}
/* eslint-enable class-methods-use-this */

globalThis.ResizeObserver = ResizeObserverStub as unknown as typeof ResizeObserver

// jsdom lacks matchMedia, which antd's responsive components (Table, Grid) subscribe to.
if (!window.matchMedia) {
  window.matchMedia = (query: string) =>
    ({
      matches: false,
      media: query,
      onchange: null,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
      dispatchEvent: () => false
    }) as MediaQueryList
}
