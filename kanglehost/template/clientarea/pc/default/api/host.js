function kangleHostList(params) {
  return Axios.get('/home/host', { params: params });
}
function kangleHostAction(id, action, payload) {
  return Axios.post('/kanglehost/' + encodeURIComponent(id) + '/' + action, payload || {});
}
