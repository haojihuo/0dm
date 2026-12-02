//实例OSS
var client = new OSS.Wrapper({
      region: 'oss-cn-beijing',
	  secure : true,
      accessKeyId: 'LTAI5tGUSWs4Yn8jDEERr9HV',
      accessKeySecret: 'DVKiiUiEcCH5hQYNEnExbRdJsD5stG',
      bucket: 'enjiazhtechbuckets',
    });
    
    
//当前时间	
var nowDate = new Date();
var year = nowDate.getFullYear();
var month = nowDate.getMonth() + 1 < 10 ? "0" + (nowDate.getMonth() + 1):nowDate.getMonth() + 1;
var day = nowDate.getDate() < 10 ? "0" + nowDate.getDate() : nowDate.getDate();
var hour = nowDate.getHours();
var minute = nowDate.getMinutes();
var second = nowDate.getSeconds();
var dateStr = year + "" + month + "" + day;
var nowStr = year + "" + month + "" + day + "" + hour + "" + minute + "" + second;