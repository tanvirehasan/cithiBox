// Microsoft sends its sign-in window back here. Hand the answer to the cithiBox window that opened it.
// A channel, not window.opener: Microsoft's pages may cut the link between the two windows.
const answer = Object.fromEntries(new URLSearchParams(location.hash.slice(1) || location.search.slice(1)));
history.replaceState(null, '', location.pathname);
if (answer.state) {
  new BroadcastChannel('cithibox-ms').postMessage(answer);
  setTimeout(() => window.close(), 300);
}
