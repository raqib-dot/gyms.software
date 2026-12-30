const s=/^[=+\-@\t\r]/,n=/^-?\d+(\.\d+)?$/,r=t=>typeof t!="string"||t.length<2||n.test(t)?t:s.test(t)?`'${t}`:t;export{r as c};
