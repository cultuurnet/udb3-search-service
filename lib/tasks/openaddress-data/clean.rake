namespace = File.basename(File.expand_path('..', __FILE__))

namespace "#{namespace}" do
  desc 'Remove generated files.'
  task :clean do |task|
    FileUtils.cd(ROOT_DIR) {
      FileUtils.rm_r('data', :force => true)
    }
  end
end
