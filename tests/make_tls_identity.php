<?php
$dir=$argv[1];$conf=$dir.'/strict.cnf';
file_put_contents($conf,"[req]\ndistinguished_name=dn\n[dn]\nCN=unused\n[ca_ext]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[good_ext]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:localhost\n[wrong_ext]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:wrong.invalid\n");
$opts=array('config'=>$conf,'private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA,'digest_alg'=>'sha256');
$caKey=openssl_pkey_new($opts);$caCsr=openssl_csr_new(array('commonName'=>'TestRoot'),$caKey,$opts);
$ca=openssl_csr_sign($caCsr,null,$caKey,1,array_merge($opts,array('x509_extensions'=>'ca_ext')));
$otherKey=openssl_pkey_new($opts);$otherCsr=openssl_csr_new(array('commonName'=>'UnrelatedTestRoot'),$otherKey,$opts);
$other=openssl_csr_sign($otherCsr,null,$otherKey,1,array_merge($opts,array('x509_extensions'=>'ca_ext')));
if(!$ca || !$other)exit(1);
openssl_x509_export_to_file($ca,$dir.'/ca.pem');openssl_x509_export_to_file($other,$dir.'/other-ca.pem');
foreach(array('good','wrong') as $mode) {
    $key=openssl_pkey_new($opts);$csr=openssl_csr_new(array('commonName'=>'unrelated-cn.invalid'),$key,$opts);
    $cert=openssl_csr_sign($csr,$ca,$caKey,1,array_merge($opts,array('x509_extensions'=>$mode.'_ext')));
    if(!$key || !$csr || !$cert)exit(2);
    openssl_pkey_export_to_file($key,$dir.'/'.$mode.'-key.pem',null,$opts);openssl_x509_export_to_file($cert,$dir.'/'.$mode.'-cert.pem');
}
echo "fixtures generated\n";
