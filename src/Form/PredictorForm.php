<?php
namespace Drupal\thinkrium_predictor\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;

final class PredictorForm extends FormBase {
  public function getFormId(): string { return 'thinkrium_predictor_form'; }
  public function buildForm(array $form, FormStateInterface $state): array {
    $types = \Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple();
    $bundles = [];
    foreach ($types as $id => $type) { $bundles[$id] = $type->label(); }
    $bundle = $state->getValue('bundle') ?: array_key_first($bundles);
    $form['bundle'] = ['#type'=>'select','#title'=>$this->t('Content type'),'#options'=>$bundles,'#default_value'=>$bundle,'#ajax'=>['callback'=>'::refresh','wrapper'=>'predictor-fields'],'#limit_validation_errors'=>[]];
    $form['fields'] = ['#type'=>'container','#attributes'=>['id'=>'predictor-fields']];
    $dates = ['created'=>$this->t('Created date')]; $numbers = [];
    if ($bundle && isset($bundles[$bundle])) {
      foreach (\Drupal::service('entity_field.manager')->getFieldDefinitions('node',$bundle) as $id=>$def) {
        if ($def->getFieldStorageDefinition()->getCardinality() !== 1) { continue; }
        if ($def->getType() === 'datetime') { $dates[$id] = $def->getLabel(); }
        if (in_array($def->getType(), ['integer','decimal','float'], TRUE) && $def instanceof \Drupal\field\FieldConfigInterface) { $numbers[$id] = $def->getLabel(); }
      }
    }
    $form['fields']['date'] = ['#type'=>'select','#title'=>$this->t('Date field'),'#options'=>$dates];
    $form['fields']['numeric'] = ['#type'=>'select','#title'=>$this->t('Numeric field'),'#options'=>$numbers,'#empty_option'=>$this->t('Select a numeric field'),'#required'=>TRUE];
    $form['days'] = ['#type'=>'number','#title'=>$this->t('Forecast days'),'#default_value'=>30,'#min'=>1,'#max'=>365,'#required'=>TRUE];
    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = ['#type'=>'submit','#value'=>$this->t('Generate forecast')];
    if ($result = $state->get('forecast')) { $form['result'] = $result; }
    return $form;
  }
  public function refresh(array &$form, FormStateInterface $state): array { return $form['fields']; }
  public function submitForm(array &$form, FormStateInterface $state): void {
    $state->setRebuild(); $state->set('forecast', NULL);
    $bundle=$state->getValue('bundle'); $date=$state->getValue('date'); $numeric=$state->getValue('numeric'); $days=(int)$state->getValue('days');
    $storage=\Drupal::entityTypeManager()->getStorage('node');
    $ids=$storage->getQuery()->accessCheck(TRUE)->condition('type',$bundle)->condition('status',1)->sort('nid','DESC')->range(0,10001)->execute();
    if (count($ids)>10000) { $this->messenger()->addError($this->t('More than 10,000 records; narrow the dataset before forecasting.')); return; }
    $daily=[];
    foreach (array_chunk($ids,200) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        if (!$node->access('view') || !$node->hasField($numeric) || !$node->hasField($date) || !$node->get($numeric)->access('view') || !$node->get($date)->access('view')) { continue; }
        $v=$node->get($numeric)->value; $d=$node->get($date)->value;
        if (!is_numeric($v) || !is_finite((float)$v) || !$d) { continue; }
        try { $day=$date==='created' ? gmdate('Y-m-d',(int)$d) : (new \DateTimeImmutable($d,new \DateTimeZone('UTC')))->format('Y-m-d'); } catch (\Exception $e) { continue; }
        $daily[$day]=($daily[$day]??0)+(float)$v;
      }
      $storage->resetCache($chunk);
    }
    ksort($daily); $n=count($daily);
    if ($n<3) { $this->messenger()->addError($this->t('At least three distinct dates with numeric values are required.')); return; }
    $start=strtotime(array_key_first($daily).' UTC'); $last=strtotime(array_key_last($daily).' UTC');
    $sx=$sy=$sxx=$sxy=0.0; $actual=[];
    foreach ($daily as $d=>$y) { $x=(strtotime($d.' UTC')-$start)/86400; $sx+=$x; $sy+=$y; $sxx+=$x*$x; $sxy+=$x*$y; $actual[]=[$x,$y]; }
    $den=$n*$sxx-$sx*$sx; if ($den<=0) { return; }
    $m=($n*$sxy-$sx*$sy)/$den; $b=($sy-$m*$sx)/$n;
    $future=[]; $rows=[];
    for ($i=1;$i<=$days;$i++) { $t=$last+$i*86400; $x=($t-$start)/86400; $y=$b+$m*$x; $future[]=[$x,$y]; $rows[]=[gmdate('Y-m-d',$t),number_format($y,2,'.','')]; }
    $all=array_merge($actual,$future); $ys=array_column($all,1); $min=min($ys); $max=max($ys); $span=max(0.000001,$max-$min); $end=max(1,$future[count($future)-1][0]);
    $points=static function(array $data) use($min,$span,$end): string { return implode(' ',array_map(static fn($p)=>sprintf('%.2f,%.2f',50+650*$p[0]/$end,220-190*($p[1]-$min)/$span),$data)); };
    $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 750 260" width="100%" role="img" aria-label="Historical and forecast trend"><path d="M50 20 V220 H710" fill="none" stroke="currentColor"/><polyline fill="none" stroke="#1674b8" stroke-width="2" points="'.$points($actual).'"/><polyline fill="none" stroke="#d97706" stroke-width="2" stroke-dasharray="6 4" points="'.$points(array_merge([end($actual)],$future)).'"/><text x="50" y="15" fill="currentColor">'.htmlspecialchars(number_format($max,2)).'</text><text x="50" y="245" fill="currentColor">'.array_key_first($daily).'</text><text x="580" y="245" fill="currentColor">'.gmdate('Y-m-d',$last+$days*86400).'</text></svg>';
    $state->set('forecast',['#type'=>'container','summary'=>['#markup'=>$this->t('Linear regression: @n observed days; slope @m units/day. Daily totals; missing days excluded. Blue: actual. Dashed orange: forecast (first segment connects last observation). Estimates are not guarantees.',['@n'=>$n,'@m'=>round($m,4)])],'chart'=>['#markup'=>Markup::create($svg)],'table'=>['#type'=>'table','#header'=>[$this->t('UTC date'),$this->t('Forecast')],'#rows'=>$rows]]);
  }
}
