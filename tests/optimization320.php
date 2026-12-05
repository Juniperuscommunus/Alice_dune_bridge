<?php
require dirname(__FILE__).'/fixtures318.php';
list($b,$d,$h,$j,$v)=start318('opt');check($b->pollInterval()===0.75,'steady playback polling unchanged');
$b->update(state('next-opt'));check($b->loadingJob!=='' && $b->pollInterval()===0.2,'preparation uses 200ms polls');
$before=count($h->commands);$b->checkLoading($h->s);check(count($h->commands)===$before,'loading reuses supplied live snapshot without a second HTTP call');
$b->checkLoading();check(count($h->commands)===$before+1,'standalone loading check still fetches live status');
$before=count($h->commands);tick318($b);check(count($h->commands)===$before+1,'loading tick uses exactly one status request');
$j->ready($b->loadingJob);tick318($b);check($b->pending && $b->pollInterval()===0.2,'launch confirmation uses fast polling');
tick318($b);$h->s['playback_position']='1';tick318($b);check(!$b->pending && $b->pollInterval()===0.75,'confirmation restores ordinary polling');$b->disconnect();
echo 'TOTAL '.$checks." optimization contracts passed\n";
