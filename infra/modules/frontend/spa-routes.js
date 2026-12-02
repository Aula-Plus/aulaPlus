// Client-side routes (no file extension in the last segment) get the SPA
// shell; real files (assets, favicon) pass through untouched.
function handler(event) {
  var request = event.request;
  var last = request.uri.split('/').pop();
  if (last.indexOf('.') === -1) {
    request.uri = '/index.html';
  }
  return request;
}
