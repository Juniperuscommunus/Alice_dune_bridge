<?php
$opts=array('private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA,'config'=>$argv[2]);
$key=openssl_pkey_new($opts);
$csr=openssl_csr_new(array('commonName'=>'localhost'),$key,$opts);
$cert=openssl_csr_sign($csr,null,$key,1,array('digest_alg'=>'sha256','config'=>$argv[2]));
if(!$key || !$csr || !$cert) exit(1);
openssl_pkey_export_to_file($key,$argv[1].'/key.pem',null,$opts);
openssl_x509_export_to_file($cert,$argv[1].'/cert.pem');
