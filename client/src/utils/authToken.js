// Read the (signed) login token's payload in the browser, e.g. to know the user's id.
// Only for display: the server checks the signature, the browser can't and doesn't need to.
export function decodeTokenPayload(token) {
  try {
    if (!token) return null;
    const part = token.includes('.') ? token.split('.')[1] : token;
    let b64 = part.replace(/-/g, '+').replace(/_/g, '/');
    while (b64.length % 4) b64 += '=';
    return JSON.parse(atob(b64));
  } catch {
    return null;
  }
}
