const template = document.getElementById('kanglehostList');
Vue.prototype.lang = Object.assign(window.lang, window.module_lang);

new Vue({
  components: {
    asideMenu,
    topMenu,
    pagination,
    productFilter,
    batchRenewpage,
  },
  created() {
    this.analysisUrl();
    this.getCommonData();
    this.getList();
  },
  data() {
    return {
      params: {
        page: 1,
        limit: 20,
        pageSizes: [20, 50, 100],
        total: 0,
        orderby: 'id',
        sort: 'desc',
        keywords: '',
        status: '',
        m: null,
        tab: 'using',
      },
      expiring_count: 0,
      hostList: [],
      self_defined_field: [],
      multipleSelection: [],
      commonData: {},
      loading: false,
      error: '',
      countData: {},
      submitLoading: false,
      status: {
        Unpaid: { text: lang.common_cloud_text88, color: '#F64E60', bgColor: '#FFE2E5' },
        Pending: { text: lang.common_cloud_text89, color: '#3699FF', bgColor: '#E1F0FF' },
        Active: { text: lang.common_cloud_text90, color: '#1BC5BD', bgColor: '#C9F7F5' },
        Suspended: { text: lang.common_cloud_text91, color: '#F0142F', bgColor: '#FFE2E5' },
        Deleted: { text: lang.common_cloud_text92, color: '#9696A3', bgColor: '#F2F2F7' },
        Failed: { text: lang.common_cloud_text93, color: '#FFA800', bgColor: '#FFF4DE' },
        Grace: { text: lang.product_status7, color: '#876000', bgColor: '#FFF4DE' },
        Keep: { text: lang.product_status8, color: '#876000', bgColor: '#FFF4DE' },
      },
      statusSelect: [
        { id: 1, status: 'Unpaid', label: lang.common_cloud_text88 },
        { id: 2, status: 'Pending', label: lang.common_cloud_text89 },
        { id: 3, status: 'Active', label: lang.common_cloud_text90 },
        { id: 4, status: 'Suspended', label: lang.common_cloud_text91 },
        { id: 5, status: 'Deleted', label: lang.common_cloud_text92 },
      ],
    };
  },
  filters: {
    formateTime(time) {
      return time ? formateDate(time * 1000) : '--';
    },
  },
  methods: {
    statusBadge(status) {
      return Object.prototype.hasOwnProperty.call(this.status, status)
        ? this.status[status]
        : { text: status || '--', color: '#69788F', bgColor: '#F2F4F7' };
    },
    cycleName(row) {
      return row.billing_cycle_name || ({free:'免费',onetime:'一次性',monthly:'月付',quarterly:'季付',semiannually:'半年付',annually:'年付',biennially:'两年付',triennially:'三年付'})[row.billing_cycle] || row.billing_cycle;
    },
    analysisUrl() {
      this.params.m = new URLSearchParams(window.location.search).get('m');
    },
    getCommonData() {
      try {
        this.commonData = JSON.parse(localStorage.getItem('common_set_before')) || {};
      } catch (error) {
        this.commonData = {};
      }
      document.title = this.commonData.website_name
        ? this.commonData.website_name + ' - 虚拟主机'
        : '虚拟主机';
    },
    getList() {
      this.loading = true;
      this.error = "";
      const revision = this.requestRevision = (this.requestRevision || 0) + 1;
      kangleHostList(this.params).then((res) => {
        if(revision !== this.requestRevision) return;
        if (!res.data || res.data.status !== 200) throw new Error((res.data && res.data.msg) || '加载失败');
        const data = res.data.data || {};
        this.hostList = data.list || [];
        this.expiring_count = data.expiring_count || 0;
        this.self_defined_field = data.self_defined_field || [];
        this.params.total = data.count || 0;
        this.countData = data;
      }).catch((err) => {
        if(revision !== this.requestRevision) return;
        this.hostList = [];
        this.params.total = 0;
        this.error = err.message || '加载失败';
      }).finally(() => {
        if(revision !== this.requestRevision) return;
        this.loading = false;
        this.submitLoading = false;
      });
    },
    inputChange() {
      this.submitLoading = true;
      this.params.page = 1;
      this.getList();
    },
    clearKey() {
      this.params.keywords = '';
      this.inputChange();
    },
    sizeChange(size) {
      this.params.limit = size;
      this.params.page = 1;
      this.getList();
    },
    currentChange(page) {
      this.params.page = page;
      this.getList();
    },
    handleSelectionChange(list) {
      this.multipleSelection = list;
    },
    toDetail(row) {
      window.location.href = 'productdetail.htm?id=' + row.id;
    },
  },
}).$mount(template);
